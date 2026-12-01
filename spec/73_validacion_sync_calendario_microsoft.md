---
tipo: spec
numero: 73
modulo: Calendario y Eventos
dominio: CAL
estado: PEND
tags: [spec, calendario, validacion, microsoft]
relacionados:
  - "[[45_sincronizacion_calendarios_externos|Spec 45]]"
  - "[[62_sincronizacion_calendarios_externos|Spec 62]]"
---

# [[73_validacion_sync_calendario_microsoft|Spec 73]] — Validación — Sincronización `apps/calendar` ↔ Microsoft Outlook

| Campo | Valor |
|---|---|
| Tipo | Validación (sin cambios de código) |
| Fecha | 2026-11-25 |
| Alcance | Conexión Microsoft desde `users/profile`, OAuth/tokens, pull/push con Microsoft Graph, visualización en `apps/calendar`, aislamiento, jobs |
| Specs relacionadas | [Spec 45](45_sincronizacion_calendarios_externos.md) (base, `PART`), [Spec 62](62_sincronizacion_calendarios_externos.md) (gaps, marcada `DONE` con Fase 4 "Tests y Validación" pendiente) |
| Estado de la funcionalidad | **No validable todavía** — ver §5 (6 hallazgos de severidad alta) y §8 (preguntas abiertas) |

> Convención de severidad usada en §5: **Alta** = exposición de datos/seguridad o comportamiento central roto en casos comunes · **Media** = incorrecto en escenarios concretos o degradación silenciosa · **Baja** = cosmético, ruido o mantenibilidad.

---

## 1. Resumen del funcionamiento actual

### 1.1 Lo esencial en 6 puntos

1. **Hay dos modos de autenticación con Microsoft, y el código elige solo**:
   - **Modo aplicación (app-only)**: si el tenant tiene una app de Entra ID con el permiso *de aplicación* `Calendars.ReadWrite` y se puede obtener un token `client_credentials`, la app accede al buzón **por el email del usuario de VITE-IT** (`/users/{email}/events`). No hay consentimiento por usuario: el botón "Conectar" responde `auto_connected: true` sin redirigir a Microsoft.
   - **Modo delegado**: si no hay token de aplicación (p. ej. cuentas personales `@outlook.com`), OAuth 2.0 *authorization code* clásico contra `login.microsoftonline.com/{MICROSOFT_TENANT_ID|common}` con scopes `Calendars.ReadWrite offline_access User.Read`; usa `/me/events`.
   - No se usa MSAL: todo son llamadas HTTP directas con `Http::` de Laravel.
2. **Auto-provisión**: cada 15 min el job crea `calendar_sync_status(microsoft, active)` para **todos los usuarios** de cualquier tenant que tenga un token Microsoft de *storage*; y `POST /calendar-oauth/pull` (que el calendario llama al abrirse) lo crea para el usuario actual si el tenant tiene credenciales Microsoft (propias **o las del sistema**). En la práctica la sync Microsoft es *opt-out*, no *opt-in*.
3. **Pull (Outlook → app)**: polling cada 15 min (`PullCalendarEventsJob`) + on-demand al abrir el calendario (cooldown 15 min). Consulta `GET …/events?$filter=lastModifiedDateTime ge {since}` paginando `@odata.nextLink`. Upsert por `external_id`; `isCancelled=true` → soft delete. **Sin delta query, sin webhooks, sin `calendarView`.**
4. **Push (app → Outlook)**: `EventSyncObserver` despacha `SyncEventToCalendarJob` (cola `database`, 3 intentos) al crear/editar/borrar un evento **local**; se escribe en el calendario del **asignado** (o del creador). Los eventos importados de Outlook nunca se re-envían (anti-loop).
5. **Visualización**: `apps/calendar` es **un calendario compartido por todo el tenant**: muestra todos los eventos (locales e importados de cualquier consultor) con un badge "O" para Outlook. Drag/resize bloqueado en la UI para eventos externos; edición/borrado por modal permitidos.
6. **Desconexión Microsoft**: solo pone `status='paused'`. No borra token delegado ni eventos, y —ver H3— no detiene realmente la sync.

### 1.2 Diagrama de secuencia (conectar → sincronizar → mostrar → desconectar)

```mermaid
sequenceDiagram
    autonumber
    actor C as Consultor
    participant P as users/profile<br/>(CalendarConnections.vue)
    participant API as UserCalendarOAuthController
    participant TS as OAuthTokenService
    participant E as Microsoft Entra ID
    participant DB as MySQL<br/>(calendar_sync_status,<br/>oauth_tokens, events)
    participant J as PullCalendarEventsJob<br/>(scheduler 15 min)
    participant S as CalendarSyncService
    participant G as Microsoft Graph
    participant V as apps/calendar.vue

    rect rgb(235,245,255)
    Note over C,E: CONECTAR
    C->>P: Clic "Conectar" (Microsoft)
    P->>API: GET /api/calendar-oauth/microsoft/redirect
    API->>TS: getMicrosoftApplicationToken(tenant)
    TS->>E: POST /{directory_id}/oauth2/v2.0/token<br/>grant_type=client_credentials, scope=.default
    alt Modo aplicación (token obtenido)
        E-->>TS: access_token (app-only)
        API->>DB: updateOrCreate sync_status(microsoft, active)
        API-->>P: { auto_connected: true }
    else Modo delegado (sin token de aplicación)
        E-->>TS: error → null
        API->>API: state = random(40) → Cache 10 min
        API-->>P: { url: login.microsoftonline.com/.../authorize }
        P->>E: redirect (window.location)
        C->>E: Login + consentimiento<br/>(Calendars.ReadWrite, offline_access, User.Read)
        E->>API: GET /api/calendar-oauth/microsoft/callback?code&state (sin auth)
        API->>API: Cache::pull(state) → user_id
        API->>E: POST /token (authorization_code)
        E-->>API: access + refresh token
        API->>DB: oauth_tokens(purpose=calendar) cifrado<br/>+ sync_status active
        API->>S: pullEvents(user) — backfill inicial síncrono
        API-->>P: 302 /users/profile?calendar_connected=microsoft
    end
    end

    rect rgb(240,255,240)
    Note over J,G: SINCRONIZAR (pull)
    J->>DB: provisionMicrosoftUsers() — crea sync active a todos
    J->>DB: sync_status active y last_pull_at < now-15min
    loop por (usuario, proveedor)
        J->>S: pullEvents(user, microsoft)
        S->>TS: token app-only (o delegado + refresh)
        S->>G: GET /users/{email}/events (o /me/events)<br/>$filter=lastModifiedDateTime ge since
        G-->>S: páginas (@odata.nextLink)
        S->>DB: upsert events (sync_source=outlook)<br/>isCancelled → soft delete
        S->>DB: last_pull_at=now / error_count++ (5 → error)
    end
    end

    rect rgb(255,250,235)
    Note over C,G: MOSTRAR y PUSH
    C->>V: Abre calendario
    V->>API: POST /api/calendar-oauth/pull (on-demand, cooldown 15 min)
    V->>API: GET /api/events?start&end (todos los eventos del tenant)
    API-->>V: eventos locales + importados (badge G/O)
    C->>V: Crea/edita evento local
    V->>API: POST/PUT /api/events
    API->>DB: Event saved → EventSyncObserver
    DB-->>J: SyncEventToCalendarJob (queue)
    J->>S: pushEvent(event, asignado)
    S->>G: POST/PATCH …/events (buzón del asignado)
    end

    rect rgb(255,240,240)
    Note over C,DB: DESCONECTAR
    C->>P: Clic "Desconectar"
    P->>API: POST /api/calendar-oauth/microsoft/disconnect
    API->>DB: sync_status = paused (token y eventos se conservan)
    Note over S,G: ⚠ paused sigue contando como conectado<br/>para push y pull on-demand (H3)
    end
```

### 1.3 Archivos clave

| Capa | Archivo | Responsabilidad |
|---|---|---|
| Rutas | `routes/api.php:304-313` | `status`, `pull`, `{provider}/redirect`, `{provider}/disconnect`, `{provider}/retry` (grupo `auth:sanctum + tenant + ensure.single.session`, sin permiso específico) |
| Rutas | `routes/api.php:402-403` | `GET /calendar-oauth/{provider}/callback` — **sin autenticación**, `throttle:login` |
| Controller | `app/Http/Controllers/Api/UserCalendarOAuthController.php` | redirect (38), callback (84), status (181), disconnect (231), retry (264), pull on-demand (310), URL/intercambio Microsoft (371, 411) |
| Servicio | `app/Services/Calendar/CalendarSyncService.php` | pushEvent (26), deleteExternalEvent (64), pullEvents (75), circuit breaker (122), upsert (140), resolución de token/modo (220) |
| Servicio | `app/Services/Calendar/MicrosoftCalendarService.php` | Llamadas Graph: create (38), update (56), delete (74), list (83), mapeo (117, 142) |
| Tokens | `app/Services/OAuthTokenService.php` | refresh con lock (117), tokens de calendario de usuario (225-289), token de aplicación (296), `tid` desde token de storage (351), refresh Microsoft (396) |
| Credenciales | `app/Services/OAuthCredentialService.php:32-55` | Credenciales del tenant (`ms_client_id/secret/directory_id`) con *fallback* a las del sistema (`config/services.php:34-39`) |
| Jobs | `app/Jobs/PullCalendarEventsJob.php` | Pull periódico + auto-provisión (61) — `routes/console.php:23` cada 15 min |
| Jobs | `app/Jobs/SyncEventToCalendarJob.php` | Push create/update/delete, 3 intentos, backoff 30/120/300 s |
| Observer | `app/Observers/EventSyncObserver.php` | Dispara push; anti-loop (`$isPulling`, `sync_source`) |
| Modelos | `app/Models/CalendarSyncStatus.php`, `OauthToken.php` (casts `encrypted` 26-31, `$hidden` 33-36), `Event.php` | Estado por (user, provider), tokens, eventos |
| BD | `database/migrations/2026_04_16_000003_create_calendar_sync_status_table.php` | `unique(user_id, provider)`, `status enum(active,error,paused)`, `sync_token` (sin uso) |
| Front | `resources/js/src/views/users/profile/CalendarConnections.vue` | UI conectar/desconectar/reintentar, alertas por query params |
| Front | `resources/js/src/services/calendarSyncService.ts`, `stores/calendarSync.ts` | Cliente API |
| Front | `resources/js/src/views/apps/calendar.vue` | Pull on-demand al montar (133), badges (82-90), bloqueo drag (198-201) |
| Front | `resources/js/src/components/EventFormModal.vue:495-512` | Payload de eventos (UTC; all-day solo fecha) |
| Config | `.env`: `MICROSOFT_CLIENT_ID`, `MICROSOFT_CLIENT_SECRET`, `MICROSOFT_REDIRECT_URI` (definidas); `MICROSOFT_TENANT_ID` (**no definida → `common`**); `APP_URL` (redirect URI de calendario = `{APP_URL}/api/calendar-oauth/microsoft/callback`); `QUEUE_CONNECTION=database`; `config/app.php:72` `timezone=UTC` | |
| Tenant | `tenant.settings.calendar_backfill_months` (def. 6, 1-24), `calendar_lookahead_months` (def. 12, 1-24) — G19 | |

---

## 2. Comportamiento esperado (requisitos deducidos del código)

Leyenda: **[CÓDIGO]** = comportamiento que el código implementa de forma explícita e intencional · **[SUPOSICIÓN]** = lo que el código parece pretender (comentarios, specs 45/62) pero que debes confirmar · **[REQ. USUARIO]** = requisito declarado por ti en esta solicitud.

### Conexión y autenticación
- **R1** [CÓDIGO] El consultor conecta Microsoft desde `users/profile`. Si existe token de aplicación del tenant, la conexión es inmediata (`auto_connected`), sin pantalla de Microsoft.
- **R2** [CÓDIGO] Si no hay token de aplicación, se usa OAuth delegado con scopes `Calendars.ReadWrite offline_access User.Read`, `response_mode=query`, `state` aleatorio de 40 caracteres válido 10 min y de un solo uso.
- **R3** [CÓDIGO] El callback crea/actualiza `calendar_sync_status` en `active`, ejecuta un backfill inicial (no fatal) y redirige a `/users/profile?calendar_connected=microsoft` o `?calendar_error=…`.
- **R4** [SUPOSICIÓN] La conexión es **opt-in por consultor**: sólo se sincroniza el calendario de quien pulsó "Conectar". *(El código hace lo contrario por auto-provisión — H2.)*
- **R5** [SUPOSICIÓN] Solo roles operativos (p. ej. `consultor`) pueden conectar su calendario. *(Las rutas no tienen permiso — H1/M14.)*

### Tokens
- **R6** [CÓDIGO] Tokens delegados se guardan cifrados (`encrypted`) y nunca se serializan (`$hidden`). Client secrets del tenant cifrados (`Crypt::encryptString`).
- **R7** [CÓDIGO] El token delegado se refresca automáticamente 5 min antes de expirar; el token de aplicación se cachea hasta 60 s antes de expirar.
- **R8** [SUPOSICIÓN — Spec 62 R10] Si el refresh falla (token revocado), el error debe propagarse, contar en el circuit breaker y mostrarse al usuario. *(Hoy falla en silencio — M1.)*

### Pull (Outlook → app)
- **R9** [CÓDIGO] Pull automático cada 15 min para `status=active`; on-demand al abrir el calendario con cooldown de 15 min.
- **R10** [CÓDIGO] Primera sync: ventana de `calendar_backfill_months`; siguientes: incremental desde `last_pull_at`.
- **R11** [SUPOSICIÓN — Spec 62 D2] La ventana debe referirse a **fechas del evento** (pasado N meses, futuro M meses). *(Hoy filtra por `lastModifiedDateTime` e ignora el futuro — H6.)*
- **R12** [CÓDIGO] Eventos importados: `sync_source='outlook'`, `category='personal'`, `created_by = assigned_to_id = dueño del buzón`, upsert por (`external_id`, `tenant_id`).
- **R13** [CÓDIGO] Reuniones canceladas (`isCancelled`) se eliminan (soft delete) localmente.
- **R14** [SUPOSICIÓN] Eventos **eliminados** en Outlook se eliminan en la app. *(No implementado — H6.)*
- **R15** [SUPOSICIÓN] Eventos recurrentes se muestran con sus ocurrencias. *(Spec 45 lo dejó fuera del MVP; hoy solo llega el *series master* — H6.)*
- **R16** [CÓDIGO] Paginación completa vía `@odata.nextLink`.

### Push (app → Outlook)
- **R17** [CÓDIGO] Crear/editar/borrar un evento local despacha un job que lo refleja en el Outlook del **asignado** (o del creador si no hay asignado).
- **R18** [CÓDIGO] Anti-loop: no se hace push durante un pull (`$isPulling`) ni de eventos con `sync_source ∈ {google, outlook}`.
- **R19** [SUPOSICIÓN — G18] Con varios proveedores conectados, el push va a todos los conectados. *(Hoy solo al primero — M4.)*

### Errores, estado y desconexión
- **R20** [CÓDIGO] Circuit breaker: 5 errores consecutivos de pull → `status='error'`; el job omite esos registros; "Reintentar" (throttle 5/min) resetea y hace pull.
- **R21** [CÓDIGO] El perfil muestra conectado/no conectado, última sync y último error.
- **R22** [CÓDIGO] Desconectar Microsoft → `status='paused'`; los eventos se conservan; no se re-provisiona.
- **R23** [SUPOSICIÓN] Tras desconectar no hay más lectura ni escritura en el Outlook del consultor. *(Falso hoy — H3.)*

### Visualización
- **R24** [CÓDIGO] Eventos importados con badge "O"; drag/resize bloqueado en UI para externos.
- **R25** [SUPOSICIÓN] Los eventos importados son de solo lectura en la app (o sus ediciones vuelven a Outlook). *(Ni lo uno ni lo otro — M7.)*
- **R26** [CÓDIGO] Fechas almacenadas en UTC; la UI convierte a la zona del navegador; all-day se envía/muestra como fecha sin hora.

### Aislamiento
- **R27** [CÓDIGO] Aislamiento entre tenants: todas las consultas filtran por `tenant_id`; la política de eventos exige mismo tenant.
- **R28** [REQ. USUARIO] Un consultor nunca debe ver ni escribir en el calendario de otro. *(Incumplido hoy por diseño del calendario compartido y por el push al asignado — H4, y a nivel Graph por H1/H5.)*

---

## 3. Matriz de validación

Columnas: **Impl.** = ¿el código cumple el requisito? · **Cobertura** = ¿está verificado? (✅ cubierto / ⚠️ parcial / ❌ sin cubrir). Hoy **no existe ningún test automatizado** de sincronización de calendario (Spec 62 Fase 4 pendiente). El único test relacionado es `tests/Feature/TenantOAuthTest.php` (guardado/borrado de credenciales del tenant).

| Req. | Impl. | Cómo se verifica | Tipo | Cobertura |
|---|---|---|---|---|
| R1 | ✅ | T-F1 (auto_connected con `Http::fake` token app) + MP-1B | Test a crear + manual | ❌ |
| R2 | ✅ | T-F2 (URL, scopes, state en cache) + T-F3 (state inválido/reusado) + MP-1A | Test a crear + manual | ❌ |
| R3 | ✅ | T-F4 (callback OK guarda token cifrado y status) + T-F5 (`error` param) + MP-1A | Test a crear + manual | ❌ |
| R4 | ❌ (H2) | T-J2 (no provisionar sin opt-in) — **depende de P1** | Test a crear | ❌ |
| R5 | ❌ (M14) | T-F10 (rol sin permiso → 403) — **depende de P4** | Test a crear | ❌ |
| R6 | ✅ | T-U9 (columna en BD ≠ texto plano; JSON sin tokens) | Test a crear | ❌ |
| R7 | ✅ | T-U10 (refresh 5 min antes) + T-U11 (cache app token) | Test a crear | ❌ |
| R8 | ❌ (M1) | T-U12 (refresh 400 → error_count++) + MP-5/MP-6 | Test a crear + manual | ❌ |
| R9 | ⚠️ (B2) | T-J1 (filtro active + 15 min) + T-F8 (cooldown) | Test a crear | ❌ |
| R10 | ✅ | T-U3 (`since` = backfill / `last_pull_at`) | Test a crear | ❌ |
| R11 | ❌ (H6) | T-U4 (ventana por fecha de evento) + MP-2 | Test a crear + manual | ❌ |
| R12 | ✅ | T-U5 (upsert sin duplicar, campos mapeados) | Test a crear | ❌ |
| R13 | ✅ | T-U6 (isCancelled → soft delete) + MP-3 | Test a crear + manual | ❌ |
| R14 | ❌ (H6) | T-U7 + MP-3 (borrar en Outlook) | Test a crear + manual | ❌ |
| R15 | ❌ (H6) | T-U8 (serie → ocurrencias) + MP-2 | Test a crear + manual | ❌ |
| R16 | ✅ | T-U2 (2 páginas `nextLink`) | Test a crear | ❌ |
| R17 | ⚠️ (M3, M5, M6) | T-J3/T-J4 (create/update/delete con `Http::fake`) + MP-4 | Test a crear + manual | ❌ |
| R18 | ✅ | T-O1 (observer no despacha en pull ni para outlook) | Test a crear | ❌ |
| R19 | ❌ (M4) | T-U13 (2 proveedores) — **depende de P6** | Test a crear | ❌ |
| R20 | ✅ | T-U14 (5 fallos → error; job lo omite; retry resetea) | Test a crear | ❌ |
| R21 | ⚠️ (M10) | T-F7 (status refleja token real) + MP-1 | Test a crear + manual | ❌ |
| R22 | ✅ | T-F6 (disconnect → paused) | Test a crear | ❌ |
| R23 | ❌ (H3) | T-U15 (paused ⇒ sin push ni pull) + MP-7 | Test a crear + manual | ❌ |
| R24 | ✅ (solo UI) | MP-4 (drag bloqueado) | Manual | ❌ |
| R25 | ❌ (M7) | MP-4 — **depende de P5** | Manual | ❌ |
| R26 | ⚠️ (M6, B4) | T-U1 (normalizeEvent tz) + T-U16 (payload all-day) + MP-2 (zona ≠ UTC) | Test a crear + manual | ❌ |
| R27 | ✅ | T-F9 (usuario tenant B no ve/edita eventos tenant A → 404/403) | Test a crear | ❌ |
| R28 | ❌ (H1, H4, H5) | T-F11 (consultor B no ve eventos importados de A) + MP-9 — **depende de P3** | Test a crear + manual | ❌ |

---

## 4. Plan de pruebas manuales

### 4.0 Preparación (una vez)

1. **Cuentas Microsoft de prueba** (nunca buzones reales de clientes):
   - Un tenant Microsoft 365 de desarrollo (Microsoft 365 Developer Program) con dos usuarios: `consultor.a@<dev>.onmicrosoft.com`, `consultor.b@<dev>.onmicrosoft.com`, y un tercer buzón `ajeno@<dev>.onmicrosoft.com` que **no** existe en VITE-IT.
   - Una cuenta personal `@outlook.com` (para el modo delegado con MSA).
2. **App registration en Entra ID** (en el tenant de desarrollo): redirect URI `{APP_URL}/api/calendar-oauth/microsoft/callback`; permiso delegado `Calendars.ReadWrite`, `offline_access`, `User.Read`. Para el **modo aplicación** añadir además el permiso *Application* `Calendars.ReadWrite` + *admin consent*. Ejecutar las pruebas **en ambos modos** (con y sin permiso de aplicación) porque el código cambia de camino automáticamente.
3. **VITE-IT**: tenant de pruebas con las credenciales en *Settings → OAuth* (`ms_client_id`, `ms_client_secret`, `ms_directory_id`); usuarios A y B con los emails de los buzones de prueba y rol `consultor`.
4. **Procesos**: `php artisan queue:work` (push) y, para controlar el pull, en lugar del scheduler ejecutar a mano:
   `php artisan tinker --execute='App\Jobs\PullCalendarEventsJob::dispatchSync();'`
5. **Consultas de inspección** (usar en cada paso):
   ```sql
   SELECT id,user_id,provider,status,error_count,last_error,last_pull_at,last_push_at FROM calendar_sync_status;
   SELECT id,user_id,provider,purpose,expires_at,LEFT(access_token,20) AS cifrado FROM oauth_tokens WHERE purpose='calendar';
   SELECT id,title,start_date,end_date,all_day,sync_source,external_id,assigned_to_id,deleted_at FROM events ORDER BY id DESC LIMIT 20;
   ```
   Y `tail -f storage/logs/laravel.log`.
6. Navegador del consultor con zona horaria **distinta de UTC** (p. ej. `America/Bogota`).

> Registra por cada paso: resultado esperado vs. obtenido, captura y salida de las consultas. Un paso falla si cualquier "Esperado" no se cumple.

### MP-1 — Conexión

| # | Paso | Esperado |
|---|---|---|
| MP-1A.1 | (Modo delegado) Usuario A → Perfil → Microsoft Outlook → **Conectar** | Redirige a `login.microsoftonline.com`; la pantalla de consentimiento lista solo calendario, acceso sin conexión y perfil básico |
| MP-1A.2 | Aceptar | Vuelve a `/users/profile?calendar_connected=microsoft`, alerta de éxito, estado "Conectado" |
| MP-1A.3 | Revisar BD | `oauth_tokens` (purpose=calendar) con `access_token` cifrado (no empieza por `eyJ`); `calendar_sync_status` active con `last_pull_at` ≠ null |
| MP-1A.4 | Recargar la página | La alerta **no** reaparece (hoy reaparece — B5) |
| MP-1A.5 | Repetir **Conectar** pero pulsar "Cancelar" en Microsoft | Vuelve con `calendar_error` y alerta de error; nada cambia en BD |
| MP-1A.6 | Abrir dos veces la URL de callback copiada (reutilizar `state`) | Segunda vez: "Invalid state parameter" |
| MP-1B.1 | (Modo aplicación) Usuario B → **Conectar** | Sin redirección; alerta de éxito inmediata (`auto_connected`). **Anotar**: Microsoft nunca pidió consentimiento a B |
| MP-1B.2 | Antes de que B conecte nada, verificar BD tras correr el job | **Observación esperada hoy (H2):** B ya tiene `calendar_sync_status` active creado por la auto-provisión. Confirmar con P1 si esto es aceptable |
| MP-1C | (Cuenta personal `@outlook.com`) Usuario con ese email → Conectar | Flujo delegado (requiere `MICROSOFT_TENANT_ID=common` y app multi-tenant + MSA); conexión exitosa |

### MP-2 — Primera sincronización

Preparar en Outlook de A **antes** de conectar: (a) evento puntual mañana 10:00-11:00 creado hace >6 meses (o importado de un .ics antiguo), (b) evento puntual en 3 meses, (c) evento de todo el día de 2 días, (d) reunión semanal recurrente con una excepción (una ocurrencia movida) y una ocurrencia eliminada, (e) evento marcado **Privado**, (f) evento con zona horaria distinta (p. ej. creado en `Europe/Madrid`), (g) evento con descripción larga con formato.

| # | Paso | Esperado |
|---|---|---|
| MP-2.1 | Conectar A y abrir `apps/calendar` | Aparecen (a)…(g) en su hora local correcta y con badge "O" |
| MP-2.2 | Verificar (a) | **Riesgo H6:** si no se modificó en los últimos 6 meses, hoy **no aparece** |
| MP-2.3 | Verificar (c) | Ocupa exactamente los 2 días (sin desfase por zona horaria) |
| MP-2.4 | Verificar (d) | Una entrada por ocurrencia, la excepción en su nueva hora, sin la ocurrencia eliminada. **Hoy (H6):** solo aparece una entrada (la serie) |
| MP-2.5 | Verificar (e) | Según P3: oculto o como "Ocupado" para otros usuarios. **Hoy:** título y cuerpo visibles para todo el tenant (H4) |
| MP-2.6 | Verificar (f) | Hora correcta convertida a la zona del navegador |
| MP-2.7 | Verificar (g) | Descripción legible. **Hoy:** HTML crudo en el textarea; editar y guardar puede fallar con 422 si > 2000 chars (M9) |
| MP-2.8 | Medir el tiempo del callback con ~500 eventos en el buzón | Responde en < 30 s sin timeout (M12) |

### MP-3 — Cambios en Outlook reflejados en la app

| # | Paso | Esperado |
|---|---|---|
| MP-3.1 | En Outlook: crear evento nuevo; ejecutar el job | Aparece en la app |
| MP-3.2 | En Outlook: cambiar título y hora; job | Se actualiza el mismo evento (mismo `id` local, sin duplicado) |
| MP-3.3 | En Outlook (como organizador): **cancelar** una reunión con asistentes; job | Desaparece (soft delete) |
| MP-3.4 | En Outlook: **eliminar** un evento propio sin asistentes; job | Desaparece. **Hoy (H6):** permanece indefinidamente |
| MP-3.5 | Abrir el calendario dos veces en < 15 min | La segunda no llama a Graph (`reason: cooldown`) |

### MP-4 — Cambios en la app reflejados en Outlook

| # | Paso | Esperado |
|---|---|---|
| MP-4.1 | A crea evento local asignado a sí mismo | Con `queue:work` activo, aparece en Outlook de A; `events.external_id` relleno; `last_push_at` actualizado |
| MP-4.2 | A edita título/hora | Se actualiza en Outlook |
| MP-4.3 | A crea evento **de todo el día** | Aparece en Outlook como todo el día. **Riesgo M6:** Graph puede rechazarlo (start = end) y no aparecer sin error visible → revisar log `createEvent failed` |
| MP-4.4 | A reasigna el evento de MP-4.1 a B | Según P5: se mueve al Outlook de B y desaparece del de A. **Riesgo M5:** queda huérfano en A y no aparece en B |
| MP-4.5 | A borra un evento local sincronizado | Se elimina en Outlook |
| MP-4.6 | A intenta arrastrar un evento con badge "O" | Bloqueado |
| MP-4.7 | A abre un evento "O" y cambia el título | Según P5. **Hoy (M7):** se guarda solo localmente, Outlook no cambia, y se sobrescribe si luego se modifica en Outlook |
| MP-4.8 | Detener `queue:work`, crear evento, reanudar | Se sincroniza al reanudar (cola `database`) |

### MP-5 — Token expirado

| # | Paso | Esperado |
|---|---|---|
| MP-5.1 | (Delegado) `UPDATE oauth_tokens SET expires_at = NOW() - INTERVAL 1 HOUR WHERE purpose='calendar' AND user_id=<A>;` y ejecutar el job | Refresca solo (nuevo `expires_at` futuro), pull exitoso |
| MP-5.2 | (Aplicación) `php artisan tinker --execute='Cache::forget("ms_app_calendar_token:<tenant_id>");'` y job | Obtiene token nuevo, pull exitoso |
| MP-5.3 | Con A y B (mismo tenant, delegado) ambos expirados, ejecutar el job | Ambos refrescan. **Riesgo M2:** el lock compartido puede devolver a uno su token expirado → 401 |

### MP-6 — Permiso revocado desde Microsoft

| # | Paso | Esperado |
|---|---|---|
| MP-6.1 | (Delegado) A revoca la app en `myaccount.microsoft.com → Privacidad/Apps`; forzar expiración (MP-5.1) y job | `calendar_sync_status` pasa a error tras reintentos y el perfil muestra el error + "Reintentar" / "Reconectar". **Hoy (M1):** sigue "Conectado", sin error, y no sincroniza |
| MP-6.2 | (Aplicación) Quitar el *admin consent* del permiso de aplicación en Entra; limpiar cache (MP-5.2); job | La app cae a modo delegado o muestra error. Documentar qué ocurre |
| MP-6.3 | Simular 5 fallos (p. ej. `client_secret` inválido en el tenant) | `status=error`; el job deja de intentar; "Reintentar" resetea (máx. 5/min) |

### MP-7 — Desconexión

| # | Paso | Esperado |
|---|---|---|
| MP-7.1 | A → Desconectar → confirmar | Estado "No conectado"; `status=paused` |
| MP-7.2 | Crear evento local asignado a A | **No** aparece en Outlook. **Hoy (H3):** sí aparece |
| MP-7.3 | Modificar algo en Outlook de A y abrir `apps/calendar` | **No** se importa. **Hoy (H3):** el pull on-demand lo importa |
| MP-7.4 | Revisar BD | Según P7: token delegado borrado. **Hoy:** el token delegado Microsoft se conserva |

### MP-8 — Reconexión

| # | Paso | Esperado |
|---|---|---|
| MP-8.1 | A vuelve a Conectar | `status=active`; sin duplicar eventos ya importados (mismos `external_id`) |
| MP-8.2 | Cambios hechos en Outlook mientras estaba desconectado | Se importan en la siguiente sync (`last_pull_at` antiguo) |

### MP-9 — Dos consultores en paralelo (aislamiento)

| # | Paso | Esperado |
|---|---|---|
| MP-9.1 | A y B conectados; ambos crean eventos en Outlook; job | Cada evento importado queda con `assigned_to_id` de su dueño |
| MP-9.2 | B abre `apps/calendar` | Según P3. **Hoy (H4):** B ve todos los eventos de Outlook de A, incluidos privados, y puede editarlos/borrarlos |
| MP-9.3 | A invita a B a una reunión en Outlook; job | Según P13: un evento o uno por consultor. **Hoy (M11):** dos eventos duplicados |
| MP-9.4 | A crea evento local asignado a B | Según P5: ¿debe escribirse en el Outlook de B? **Hoy:** se escribe |
| MP-9.5 | **(Seguridad, solo en entorno de pruebas)** Crear en VITE-IT un usuario C con email `ajeno@<dev>.onmicrosoft.com` (vía invitación sin email) y, en modo aplicación, pulsar Conectar | **Debe fallar.** **Hoy (H1):** C obtiene lectura/escritura del buzón `ajeno` sin que su dueño intervenga |
| MP-9.6 | **(Seguridad)** A obtiene la URL de `GET /api/calendar-oauth/microsoft/redirect` (DevTools) y la abre B en su navegador, autenticándose con su cuenta Microsoft | **Debe fallar** o quedar asociado a B. **Hoy (H5):** los tokens de B quedan guardados en el usuario A |
| MP-9.7 | Usuario del tenant 2 intenta `GET /api/events/{id}` de un evento del tenant 1 | 404/403 |

---

## 5. Hallazgos de la revisión de código

### Alta

| ID | Hallazgo | Ubicación | Impacto |
|---|---|---|---|
| **H1** | **Acceso a cualquier buzón de la organización con el token de aplicación, enrutado por un email no verificado.** En modo aplicación, el permiso *Application* `Calendars.ReadWrite` autoriza a la app a leer/escribir **todos** los calendarios del directorio Entra (salvo que se haya restringido con una *Application Access Policy* de Exchange, que el código no puede garantizar). El buzón se elige con `users.email` de VITE-IT. Ese email no requiere verificación en la API (ninguna ruta usa `verified`) y, con una invitación sin email (`InvitationCode::isValid(null)`), cualquiera con el código se registra con el email que quiera. Además, un admin puede cambiar emails (`UpdateUserRequest`). Resultado: un usuario registrado como `socio@firma.com` pulsa "Conectar" y obtiene `auto_connected` sobre el buzón real del socio. Si el tenant cae en las credenciales **del sistema** (`OAuthCredentialService.php:45-52`) y `MICROSOFT_TENANT_ID` apunta a un directorio concreto, el riesgo se extiende entre tenants de VITE-IT. | `UserCalendarOAuthController.php:58-66`; `CalendarSyncService.php:222-227`; `MicrosoftCalendarService.php:23-35`; `OAuthTokenService.php:296-345`; `AuthService.php:28`; `routes/api.php:304-313` | Lectura y escritura no autorizada de calendarios de terceros (datos personales, citas de clientes). Condicional a que el permiso de aplicación esté concedido (P1/P2) |
| **H2** | **Auto-provisión sin consentimiento.** `provisionMicrosoftUsers()` activa la sync Microsoft para **todos** los usuarios de cualquier tenant con token Microsoft de storage, incluidos inactivos y rol `cliente`. `pull()` hace lo mismo para el usuario actual si hay credenciales Microsoft, incluidas las del sistema, que hoy están definidas en `.env`. Contradice R4 y el "configurada desde users/profile". | `PullCalendarEventsJob.php:27, 61-81`; `UserCalendarOAuthController.php:315-323`; `OAuthCredentialService.php:45-52` | Calendarios importados (y expuestos por H4) de personas que nunca conectaron nada. El perfil muestra "Conectado" sin acción del usuario |
| **H3** | **Desconectar no detiene la sincronización.** `getConnectedProviders()` incluye `paused`, así que `pushEvent`/`deleteExternalEvent` siguen escribiendo en Outlook. `pullEvents()` solo se salta `error`, y `pull()` incluye `paused` explícitamente. `apps/calendar` llama a `pull` en cada visita, por lo que el pull continúa. El token delegado Microsoft tampoco se borra. | `CalendarSyncService.php:28, 66, 88, 200-205`; `UserCalendarOAuthController.php:235-244, 325-327`; `calendar.vue:133-137` | El consultor cree que cortó el acceso y la app sigue leyendo y escribiendo su Outlook |
| **H4** | **Eventos de Outlook visibles y editables por todo el tenant.** `GET /api/events` no filtra por usuario y `EventPolicy` solo compara `tenant_id` (view/update/delete). Los eventos importados (incluidos los marcados *Privado*: `sensitivity` no se lee en `$select`) se muestran con título y cuerpo completos a cualquier usuario del tenant (incluido rol `cliente`), que además puede editarlos o borrarlos. Incumple R28. | `EventController.php:27-32`; `EventPolicy.php:10-33`; `MicrosoftCalendarService.php:91`; `CalendarSyncService.php:175-191` | Fuga de información personal/profesional entre consultores y hacia usuarios no internos |
| **H5** | **CSRF de vinculación de cuenta en el callback OAuth.** El callback no está autenticado y asocia los tokens al `user_id` guardado con el `state`, sin comprobar que quien completa el flujo es quien lo inició. El atacante obtiene su URL de autorización (respuesta JSON de `redirect`) y se la hace abrir a la víctima: al consentir, los tokens de la víctima quedan en la cuenta del atacante y su calendario se importa a su nombre. Requiere interacción de la víctima en la pantalla de Microsoft. | `UserCalendarOAuthController.php:84-138`; `routes/api.php:402-403` | Lectura/escritura del Outlook de la víctima por el atacante (modo delegado) |
| **H6** | **El pull no refleja correctamente el calendario.** (a) Filtra por `lastModifiedDateTime ≥ since`, así que en la primera sync faltan eventos futuros que no se modificaron en los últimos N meses y entran eventos antiguos que sí se modificaron. (b) `$until` (lookahead) se recibe pero **no se usa**. (c) Usa `/events` en lugar de `/calendarView`: las series recurrentes llegan como un único *series master* sin ocurrencias ni excepciones. (d) Los eventos **eliminados** en Outlook nunca se detectan (no hay delta query; `sync_token` existe pero no se usa); solo se manejan reuniones canceladas. Spec 45 diseñó `calendarView/delta`. | `MicrosoftCalendarService.php:83-115`; `CalendarSyncService.php:100-106, 144-149`; migración `calendar_sync_status` (`sync_token`) | Calendario incompleto y desactualizado en los casos más comunes (reuniones semanales, eventos borrados, citas agendadas con antelación) |

### Media

| ID | Hallazgo | Ubicación |
|---|---|---|
| **M1** | Fallo de refresh (token revocado/expirado sin refresh) devuelve `null` y `pullEvents()` hace `return` sin registrar error: el estado queda `active`, el perfil dice "Conectado" y nada se sincroniza. Spec 62 R10 exigía lanzar excepción para el circuit breaker. | `OAuthTokenService.php:257-261`; `CalendarSyncService.php:92-95` |
| **M2** | El lock de refresh es `oauth_refresh_{tenant_id}_{provider}`: compartido por todos los usuarios del tenant y por *storage* y *calendar*. Si está ocupado, devuelve `$token->fresh()` (posiblemente aún expirado) → 401 en Graph → cuenta como error. | `OAuthTokenService.php:119-127` |
| **M3** | Errores 4xx/5xx de Graph en create/update devuelven `null` sin excepción: el job termina "OK", no reintenta y no queda rastro en `calendar_sync_status`. El borrado tampoco comprueba el resultado. | `MicrosoftCalendarService.php:44-50, 62-68, 74-81`; `CalendarSyncService.php:41-52, 72`; `SyncEventToCalendarJob.php:29-41` |
| **M4** | `pushEvent` y `deleteExternalEvent` usan el `getConnectedProvider()` *deprecated* (solo el primer proveedor). Con Google y Microsoft conectados, uno de los dos no recibe pushes. No se guarda en qué proveedor/buzón vive `external_id`. Contradice G18. | `CalendarSyncService.php:28, 66, 210-213` |
| **M5** | Al reasignar un evento ya sincronizado, el update hace `PATCH` con el `external_id` del buzón anterior sobre el buzón del nuevo asignado → 404 silencioso; el original queda huérfano en el Outlook anterior. | `CalendarSyncService.php:35-36`; `SyncEventToCalendarJob.php:31` |
| **M6** | Eventos locales de todo el día se guardan con `end_date = start_date`. Graph exige que un evento *all-day* empiece y termine a medianoche y dure ≥ 1 día, así que el push probablemente se rechaza (y por M3 sin aviso). **SUPOSICIÓN a confirmar con MP-4.3.** Además, editar en la app un all-day multi-día importado lo reduce a un día. | `EventFormModal.vue:503-508`; `MicrosoftCalendarService.php:130-138` |
| **M7** | Los eventos importados se pueden editar/borrar en la app (solo el drag está bloqueado en la UI), pero esos cambios **nunca** van a Outlook (`shouldSync` los excluye). Un cambio posterior en Outlook los sobrescribe, y un borrado local se revierte (`restore()`) si el evento vuelve a cambiar en Outlook. | `EventSyncObserver.php:42-44`; `CalendarSyncService.php:157-161`; `calendar.vue:194, 198-201` |
| **M8** | Sin manejo de throttling: un 429 (o 503) lanza `RuntimeException` sin respetar `Retry-After` ni hacer backoff, y cuenta para el circuit breaker. Picos de 429 pueden dejar cuentas en `error` hasta que el usuario pulse "Reintentar". | `MicrosoftCalendarService.php:100-102` |
| **M9** | Graph devuelve el cuerpo en HTML por defecto y se guarda tal cual. La edición valida `description max:2000`, así que guardar cualquier cambio en un evento importado con cuerpo largo falla con 422. El HTML se muestra crudo en el textarea. | `CalendarSyncService.php:165, 180`; `MicrosoftCalendarService.php:150`; `UpdateEventRequest.php:36` |
| **M10** | `status.microsoft.connected` = "existe un `calendar_sync_status` active", aunque no haya token válido (auto-provisión sin app token ni token delegado). La UI dice "Conectado" cuando no sincroniza nada. | `UserCalendarOAuthController.php:186-208, 315-323` |
| **M11** | Una misma reunión con dos consultores del tenant se importa dos veces (cada buzón tiene un `id` distinto; no se usa `iCalUId`) en el calendario compartido. | `CalendarSyncService.php:152-155`; `MicrosoftCalendarService.php:91` |
| **M12** | Trabajo pesado síncrono: backfill completo en el callback HTTP (Spec 62 R2 proponía limitar a 3 meses y no se hizo), `pull()` on-demand síncrono en la petición, y el job procesa todos los usuarios en serie con `timeout=600`. Con muchos usuarios o buzones grandes hay timeouts. | `UserCalendarOAuthController.php:155-163, 310-366`; `PullCalendarEventsJob.php:23, 37-52` |
| **M13** | La URL de autorización y el intercambio usan `config('services.microsoft.tenant')` (sistema) aunque el tenant tenga su propio `ms_directory_id`; el refresh usa siempre `/common`. Con `MICROSOFT_TENANT_ID` específico, tenants con su propia app Entra en otro directorio no pueden conectar. | `UserCalendarOAuthController.php:373, 413`; `OAuthTokenService.php:404` |
| **M14** | Las rutas `calendar-oauth/*` no tienen `permission:` ni `role:`: cualquier usuario autenticado del tenant (incl. `cliente`, `contador`) puede conectar, desconectar o disparar pulls. | `routes/api.php:304-313` |

### Baja

| ID | Hallazgo | Ubicación |
|---|---|---|
| B1 | `pull()` recorre los status pero llama `pullEvents($user)` **sin proveedor**: cada iteración sincroniza todos los proveedores (llamadas duplicadas, cooldown por proveedor ignorado). | `UserCalendarOAuthController.php:343-350` |
| B2 | Scheduler cada 15 min + filtro estricto `last_pull_at < now-15min`: por milisegundos el job puede saltarse una ejecución (intervalo efectivo de 30 min). | `PullCalendarEventsJob.php:29-33`; `routes/console.php:23` |
| B3 | Si el token de aplicación falla (p. ej. credenciales del sistema con `common`), no se cachea el fallo: se pide token a Entra en cada pull/redirect y se escribe un `Log::error` cada vez. | `OAuthTokenService.php:296-337` |
| B4 | `since` se formatea con sufijo `Z` sin convertir a UTC: correcto mientras `app.timezone=UTC`, incorrecto si cambia. | `MicrosoftCalendarService.php:89` |
| B5 | Los query params `calendar_connected`/`calendar_error` no se limpian (Spec 62 R6): la alerta reaparece al recargar, y cualquiera puede mostrar un texto arbitrario en el diálogo de error con un enlace manipulado (se renderiza como `text`, sin XSS). | `CalendarConnections.vue:131-151` |
| B6 | `retry` devuelve `$e->getMessage()` al cliente; `createEvent` registra el cuerpo completo de la respuesta de Graph en el log. | `UserCalendarOAuthController.php:295-299`; `MicrosoftCalendarService.php:45-48` |
| B7 | El callback no verifica que el usuario/tenant sigan activos antes de guardar tokens. | `UserCalendarOAuthController.php:116` |
| B8 | `scopeInDateRange` filtra solo por `start_date`: eventos de varios días que empiezan antes del rango visible no se muestran. | `Event.php:120-125` |
| B9 | Deuda técnica: `sync_token` sin uso, `getConnectedProvider()` *deprecated* aún en uso, `getProviderService()` sin uso, tipo TS `getRedirectUrl(): {url}` no contempla `auto_connected`. | `CalendarSyncService.php:210-247`; `calendarSyncService.ts:25-28` |
| B10 | Proceso: Spec 62 figura `DONE` en `spec/INDEX.md` con la Fase 4 (tests y validación) pendiente, en contra del DoD de `CLAUDE.md`. El cambio a permisos de aplicación (commits "Sync calendars") no está documentado en ninguna spec. | `spec/INDEX.md:121`; `spec/62_…md:614` |

### Lo que está bien

- Tokens delegados y secretos de tenant cifrados en reposo y fuera de las respuestas JSON (`OauthToken.php:26-36`, `Tenant.php:94`).
- `state` aleatorio, con expiración y de un solo uso (`Cache::pull`).
- Scopes delegados mínimos para una sync bidireccional (`Calendars.ReadWrite`, `offline_access`, `User.Read`).
- Aislamiento entre tenants consistente: todas las consultas de sync filtran `tenant_id` explícitamente (necesario porque `TenantScope` no aplica en jobs sin `Auth`).
- Anti-loop correcto (`$isPulling` en `finally` + exclusión por `sync_source`) y `PullCalendarEventsJob` `ShouldBeUnique` (G8).
- Paginación completa y circuit breaker con reintento manual limitado (`throttle:5,1`).

---

## 6. Tests automatizados propuestos (no implementados)

Convenciones: MySQL `vite_it_testing` (ver `CLAUDE.md`), `RefreshDatabase`, **todas** las llamadas externas con `Http::fake()` y `Http::preventStrayRequests()`, `Queue::fake()` / `Bus::fake()` para jobs, `Cache` en driver `array`. Fixtures JSON de Graph en `tests/Fixtures/graph/` (evento simple, all-day, serie + ocurrencias, cancelado, privado, página con `@odata.nextLink`, 429 con `Retry-After`).

### Unitarios / servicio

| ID | Clase | Caso |
|---|---|---|
| T-U1 | `MicrosoftCalendarServiceTest` | `normalizeEvent`: UTC y zona no-UTC, all-day, `isCancelled`, sin `subject` → "(Sin titulo)" |
| T-U2 | idem | `listEvents` sigue `@odata.nextLink` (2 páginas) y no reenvía `$filter` en la 2ª |
| T-U3 | idem | `listEvents` envía `$filter` con `since` correcto; con `withUser()` usa `/users/{email}/events` (email URL-encoded) y sin él `/me/events` |
| T-U4 | idem | (tras decidir P8/H6) la ventana usa `calendarView?startDateTime&endDateTime` con backfill/lookahead |
| T-U5 | `CalendarSyncServiceTest` | `processExternalEvents`: crea con `sync_source=outlook`, `assigned_to_id=user`; segunda pasada actualiza sin duplicar |
| T-U6 | idem | `isCancelled` → soft delete; evento restaurado si reaparece |
| T-U7 | idem | (tras H6) evento ausente en delta `@removed` → soft delete |
| T-U8 | idem | (tras P8) serie semanal → N ocurrencias, excepción movida, ocurrencia borrada ausente |
| T-U9 | `OauthTokenTest` | `access_token`/`refresh_token` cifrados en BD (`DB::table` ≠ valor plano) y ausentes en `toArray()` |
| T-U10 | `OAuthTokenServiceTest` | `getValidUserCalendarToken` refresca si expira en < 5 min; guarda nuevo `refresh_token` si viene |
| T-U11 | idem | `getMicrosoftApplicationToken` cachea; 2ª llamada no hace HTTP |
| T-U12 | idem + sync | Refresh 400 (`invalid_grant`) → `pullEvents` incrementa `error_count` y deja `last_error` (hoy falla — M1) |
| T-U13 | `CalendarSyncServiceTest` | Usuario con Google + Microsoft: `pushEvent` llega a ambos (hoy falla — M4) |
| T-U14 | idem | 5 fallos consecutivos → `status=error`; `pullEvents` no llama HTTP en `error`; `$isPulling` vuelve a `false` tras excepción |
| T-U15 | idem | `status=paused` ⇒ `pushEvent`, `deleteExternalEvent` y `pullEvents` no hacen HTTP (hoy falla — H3) |
| T-U16 | `MicrosoftCalendarServiceTest` | `toMicrosoftEvent` all-day: start/end a medianoche y end = start + 1 día (hoy falla — M6) |
| T-U17 | idem | 429 con `Retry-After` → reintento/backoff, sin contar como error permanente (tras M8) |

### Feature (HTTP)

| ID | Clase | Caso |
|---|---|---|
| T-F1 | `CalendarOAuthControllerTest` | `redirect` con token de aplicación disponible → `auto_connected: true`, status active |
| T-F2 | idem | `redirect` sin token de aplicación → `url` con `client_id`, scopes exactos, `redirect_uri`, `state` presente en cache |
| T-F3 | idem | `callback` con `state` inválido/expirado/reutilizado → redirect con `calendar_error`; sin token guardado |
| T-F4 | idem | `callback` OK (token endpoint fake) → `oauth_tokens` cifrado, status active, backfill invocado; fallo del backfill no rompe la conexión |
| T-F5 | idem | `callback?error=access_denied` → redirect con error, sin cambios |
| T-F6 | idem | `disconnect` microsoft → `paused`; 404 si no existe |
| T-F7 | idem | `status` no reporta `connected=true` sin token utilizable (hoy falla — M10) |
| T-F8 | idem | `pull` respeta cooldown de 15 min por proveedor |
| T-F9 | `EventIsolationTest` | Usuario del tenant B: `GET/PUT/DELETE /api/events/{id_tenant_A}` → 404/403; `GET /api/events` no incluye eventos de A |
| T-F10 | `CalendarOAuthControllerTest` | Rol sin permiso (según P4) → 403 en redirect/pull/disconnect (DoD) |
| T-F11 | `EventIsolationTest` | (según P3) consultor B no ve/edita eventos `sync_source=outlook` de A |
| T-F12 | idem | (H5) `callback` completado sin sesión del usuario que inició el flujo → rechazado |
| T-F13 | idem | (H1) modo aplicación: usuario con email no verificado → no puede conectar |

### Jobs / observer

| ID | Clase | Caso |
|---|---|---|
| T-J1 | `PullCalendarEventsJobTest` | Procesa solo `active` con `last_pull_at` nulo o > 15 min; error de un usuario no detiene a los demás |
| T-J2 | idem | (según P1) no crea `calendar_sync_status` para usuarios que no conectaron / inactivos / `cliente` |
| T-J3 | `SyncEventToCalendarJobTest` | create → POST al buzón del asignado; guarda `external_id`, `last_push_at` |
| T-J4 | idem | update → PATCH; delete → DELETE (404 tratado como éxito); fallo 4xx marca error/reintenta (tras M3) |
| T-J5 | idem | reasignación A→B (según P5): borra en A y crea en B (hoy falla — M5) |
| T-O1 | `EventSyncObserverTest` | No despacha si `$isPulling` o `sync_source ∈ {google,outlook}`; despacha para local |

---

## 7. Criterios para dar la funcionalidad por validada

1. **Preguntas abiertas (§8) respondidas** y los requisitos marcados [SUPOSICIÓN] confirmados o reescritos en esta spec.
2. **H1-H6 corregidos** o, para cada uno, una aceptación de riesgo explícita y por escrito del responsable del producto (con H1, H4 y H5 no se recomienda aceptar el riesgo: involucran datos personales de terceros).
3. Hallazgos **Media** corregidos o registrados como `DT-NN` en `MEMORY.md` con responsable.
4. **Tests de §6** implementados para todos los requisitos confirmados, en verde con `./vendor/bin/phpunit`, incluidos los de autorización y aislamiento multi-tenant que exige el DoD (rol sin permiso → 403, otro tenant → 404, rol con permiso → éxito).
5. **Plan manual §4 ejecutado completo en los dos modos** (aplicación y delegado) más la cuenta personal, con evidencia (capturas + consultas SQL) archivada, y **MP-9.5 / MP-9.6 fallando como se espera** (es decir, ataques bloqueados).
6. Matriz §3 sin filas ❌ en "Impl." para requisitos confirmados y con "Cobertura" ✅ (⚠️ solo con justificación).
7. Configuración de producción verificada: valor de `MICROSOFT_TENANT_ID`, permisos concedidos en Entra (y *Application Access Policy* si se usa modo aplicación), redirect URI registrada, `queue:work` y scheduler activos.
8. `spec/INDEX.md` actualizado: Spec 62 de `DONE` a `PART` hasta cumplir lo anterior; documentar en una spec la decisión de usar permisos de aplicación.

---

## 8. Preguntas abiertas

No se asumen respuestas; cada una condiciona requisitos, tests o severidades.

| # | Pregunta | Afecta |
|---|---|---|
| P1 | ¿Qué modo de autenticación es el previsto en producción: **permisos de aplicación** (todas las cuentas de la organización, sin consentimiento individual) o **delegado opt-in** por consultor? Si es de aplicación, ¿se configuró una *Application Access Policy* en Exchange Online para limitar los buzones accesibles? | R1, R4, H1, H2 |
| P2 | ¿Cada tenant (firma) registra su propia app en Entra ID (`ms_client_id/secret/directory_id` en Settings) o se usan las credenciales del sistema? ¿Qué valor tiene `MICROSOFT_TENANT_ID` en producción? ¿La app es *single-tenant*, *multi-tenant*, y admite cuentas personales `@outlook.com`? | H1, M13, MP-1C |
| P3 | ¿Los eventos importados del Outlook de un consultor deben verlos los demás usuarios del tenant? ¿Todos, solo título "Ocupado", o nada? ¿Y los marcados como **Privado**? ¿Qué ve un usuario con rol `cliente`? | R28, H4, T-F11 |
| P4 | ¿Qué roles pueden conectar su calendario Microsoft (`consultor`, `apoyo`, `admin`, `contador`, `cliente`)? ¿Se necesita un permiso nuevo (p. ej. `calendar_sync.connect`)? | R5, M14, T-F10 |
| P5 | ¿Los eventos de Outlook deben ser **de solo lectura** en la app o sus ediciones deben volver a Outlook? ¿Asignar/reasignar un evento local a otro consultor debe escribir en el Outlook de ese consultor (y borrarlo del anterior)? | R25, M5, M7, MP-4.4, MP-9.4 |
| P6 | Con Google y Microsoft conectados a la vez, ¿el push debe ir a ambos o a uno preferido? | R19, M4 |
| P7 | Al desconectar: ¿se deben borrar los eventos importados?, ¿los eventos que la app creó en Outlook?, ¿revocar/borrar el token delegado? | R23, H3, MP-7 |
| P8 | ¿Deben mostrarse todas las ocurrencias de eventos recurrentes (Spec 45 lo dejó fuera del MVP)? ¿Y los eventos eliminados en Outlook deben eliminarse en la app? | R14, R15, H6 |
| P9 | ¿Solo se sincroniza el calendario principal o también calendarios secundarios o compartidos? | Alcance de H6 |
| P10 | ¿La ventana debe ser por fecha del evento (6 meses atrás, 12 adelante)? ¿Son aceptables 15 min de latencia o se quieren webhooks (*subscriptions* de Graph, con renovación periódica)? | R11, M12 |
| P11 | ¿En producción hay `queue:work` y cron activos? `pull()` está pensado para *shared hosting* sin cron; sin worker, **el push nunca se ejecuta** (`QUEUE_CONNECTION=database`). | R17, M12 |
| P12 | Si una reunión tiene a varios consultores, ¿se quiere un único evento en la app o uno por consultor? | M11, MP-9.3 |
| P13 | ¿Se deben sincronizar usuarios inactivos o con el tenant inactivo? | H2, B7 |
| P14 | ¿Cómo debe mostrarse la descripción de Outlook (HTML → texto plano, truncada)? ¿Se mantiene el límite de 2000 caracteres? | M9 |
| P15 | ¿Qué zona horaria se considera la de referencia del consultor (navegador, perfil de usuario, tenant)? Hoy solo existe la del navegador. | R26 |
