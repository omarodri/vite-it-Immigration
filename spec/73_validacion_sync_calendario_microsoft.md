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
| Estado de la funcionalidad | **No validable todavía** — ver §5 (6 hallazgos de severidad alta). Preguntas P1-P15 y Q1-Q4 respondidas el 2026-11-30 (§8, §13); evaluación y propuesta de corrección en §9-§12. Listo para redactar la spec de implementación (§12) |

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

## 8. Preguntas y respuestas (respondidas el 2026-11-30)

| # | Pregunta (resumen) | Respuesta del usuario | Decisión resultante |
|---|---|---|---|
| P1 | ¿Modo aplicación o delegado? | **Delegado.** Evaluar implicaciones | **D1** — Solo OAuth delegado. Se elimina el modo aplicación (token `client_credentials`, `auto_connected`, `/users/{email}`). Evaluación en §9.1 |
| P2 | ¿App por firma o del sistema? ¿`MICROSOFT_TENANT_ID`? ¿`@outlook.com`? | **Credenciales del sistema**; solo se sincroniza la agenda del usuario autenticado. Tenant ID `797758be-f01a-4162-bacd-ecad3ee59316` *(corregido el 2026-12-02: el valor dado inicialmente, `5dcfcd60-…`, no corresponde al directorio de Onis; el ID real se confirmó al registrar la app "VITE-IT Staging")* | **D2** — Una sola app del sistema; las credenciales Microsoft del tenant no se usan para calendario. Directorio fijo → ver implicación en §9.1 y pregunta Q1 (§13) |
| P3 | ¿Quién ve los eventos de Outlook de un consultor? | Los eventos pueden ser **públicos o privados según la elección del usuario** | **D3** — Visibilidad por evento: los públicos se ven en el calendario compartido; los privados solo los ve su dueño. Detalle pendiente en Q2 (§13) |
| P4 | ¿Qué roles pueden conectar su calendario? | Todos los usuarios con un rol con derecho de acceso. **Crear un permiso nuevo** | **D4** — Permiso nuevo `calendar_sync.connect` sembrado en **migración** (G4) y asignado a los roles que hoy tienen `events.view`: `super-admin`, `admin`, `consultor`, `apoyo` (interpretación; `contador`, `cliente` y `user` no tienen acceso al calendario) |
| P5 | ¿Solo lectura o bidireccional? ¿Asignar a otro consultor escribe en su Outlook? | **Lectura y escritura en ambas direcciones.** Sí, si es posible, añadir eventos a otro consultor | **D5** — Las ediciones en la app de un evento importado vuelven a Outlook. Un evento local asignado a otro consultor se escribe en el Outlook de **ese** consultor (con su propio token; ver §9.1). Reasignar un evento importado: pregunta Q3 (§13) |
| P6 | ¿Push a Google y Microsoft a la vez? | **No será posible conectar ambos**: son mutuamente excluyentes | **D6** — Conectar un proveedor exige que el otro esté desconectado (validado en backend). M4 deja de aplicar |
| P7 | Al desconectar, ¿qué se borra? | **No se borra nada.** Evaluar si conviene conservar el token | **D7** — Se conservan los eventos (importados y creados en Outlook). Recomendación sobre el token en §9.2: **borrarlo** |
| P8 | ¿Ocurrencias recurrentes? ¿Borrados de Outlook se reflejan? | Los borrados en Outlook **se borran en la app**. Mostrar **todas las ocurrencias** | **D8** — Pull con `calendarView/delta` (ocurrencias + excepciones + `@removed`). Resuelve H6 (c, d) |
| P9 | ¿Qué calendarios? | **Solo el calendario principal** ligado al correo | **D9** — `/me/calendarView` (calendario principal). Sin calendarios secundarios ni compartidos |
| P10 | ¿Ventana por fecha de evento? ¿Latencia o webhooks? | **Webhooks** (aclarar qué son) | **D10** — Notificaciones de cambio de Graph (webhooks) + delta query + polling de respaldo. Explicación en §9.3 |
| P11 | ¿Hay `queue:work` y cron en producción? | **Hay cron activo** en producción | **D11** — Cron confirmado. `queue:work` **no** confirmado y no está en el scheduler (`routes/console.php`): ver Q4 (§13) |
| P12 | ¿Reunión con varios consultores: un evento o uno por consultor? | **Uno por consultor** | **D12** — Se mantiene un evento por buzón. M11 deja de ser un hallazgo (es el comportamiento deseado); con D3, cada copia respeta la visibilidad de su dueño |
| P13 | ¿Sincronizar usuarios inactivos? | **No** | **D13** — Se excluyen usuarios inactivos y tenants inactivos del pull, el push, los webhooks y la renovación de suscripciones |
| P14 | ¿Cómo mostrar el cuerpo HTML? ¿Límite de 2000? | **Se mantiene el límite.** Mostrar el HTML de forma profesional y agradable | **D14** — HTML saneado en el servidor y mostrado formateado en modo lectura; edición como texto. Propuesta en §10 (R-D14) |
| P15 | ¿Zona horaria de referencia? | **La configurada en el perfil del consultor** | **D15** — `user_profiles.timezone` (ya existe; por defecto `UTC`). Implicaciones en §10 (R-D15) |

---

## 9. Evaluaciones solicitadas

### 9.1 P1 — Implicaciones del modo delegado

**Qué significa.** Cada usuario inicia sesión en Microsoft y concede a VITE-IT permiso para **su propio** calendario (`Calendars.ReadWrite`, `offline_access`, `User.Read`). La app actúa **en nombre de ese usuario** (`/me/...`) y nunca puede acceder a un buzón cuyo dueño no haya iniciado sesión.

**Ventajas (lo que resuelve):**
- **H1 desaparece.** Sin permiso de aplicación no hay acceso "a cualquier buzón por email". Hay que **quitar en Entra el permiso *Application* `Calendars.ReadWrite`** y su *admin consent* (acción manual en el portal de Azure), no solo dejar de usarlo en el código.
- **H2 desaparece.** No hay auto-provisión: solo sincroniza quien pulsa "Conectar" y completa el login (opt-in real).
- **R28 a nivel de Graph:** el token de A solo sirve para el calendario de A.

**Consecuencias y requisitos nuevos:**

| # | Implicación | Qué exige |
|---|---|---|
| I1 | **Escribir en el Outlook de otro consultor** (D5) solo es posible con el token de **ese** consultor. Si B no ha conectado su calendario, el evento asignado a B queda solo en la app | El push usa el token del asignado; si no tiene conexión activa, no se hace push y la UI lo indica ("B no tiene Outlook conectado") |
| I2 | **Directorio único** (`797758be-…`, app de un solo inquilino): solo pueden iniciar sesión cuentas de **ese** directorio de Entra (y sus invitados B2B). Cuentas `@outlook.com` y usuarios de **otras** organizaciones Microsoft 365 **no** pueden conectar | Confirmar Q1. Si las firmas tienen su propio Microsoft 365, la app debe ser **multiinquilino** (`organizations`) y el admin de cada firma puede tener que dar consentimiento |
| I3 | **Refresh contra `/common` con app de un solo inquilino** (`OAuthTokenService.php:404`). Microsoft rechaza `/common` para apps de un solo inquilino (error AADSTS50194). **Muy probable:** el token deja de refrescarse a la hora y, por M1, la sync se detiene sin error visible | Refresh (y authorize/token) contra el **mismo** directorio configurado. Verificar con MP-5.1. Sube M13 a severidad **Alta** |
| I4 | **Consentimiento:** si la organización bloquea el consentimiento de usuarios, cada consultor verá "Necesita aprobación del administrador" | Un admin de Entra concede *admin consent* a los permisos **delegados** una sola vez (no da acceso a buzones ajenos) |
| I5 | **Vida del refresh token:** ~90 días deslizantes; se invalida si el usuario cambia la contraseña, un admin revoca sesiones, o una política de acceso condicional (MFA, dispositivo) exige interacción | Detectar `invalid_grant` / `interaction_required` → `status=error` + aviso "Reconectar" en el perfil (corrige M1) |
| I6 | **H5 pasa a ser el riesgo principal**: el callback OAuth sin autenticar permite vincular el Outlook de una víctima a la cuenta del atacante | El callback debe exigir la sesión del usuario que inició el flujo (cookie de sesión + `state` ligado a esa sesión), y opcionalmente PKCE |
| I7 | **Identidad conectada:** el usuario puede iniciar sesión en Microsoft con una cuenta distinta a su email de VITE-IT | Guardar y mostrar en el perfil la cuenta conectada (`/me` → `userPrincipalName`, `id`). Recomendado: no bloquear si difiere, pero mostrarlo claramente |
| I8 | **Jobs en segundo plano** (pull, push, renovación de webhooks) funcionan sin el usuario presente gracias a `offline_access` | Sin cambios; el refresh debe ser fiable (I3) y con un lock **por usuario** (corrige M2) |
| I9 | Las credenciales Microsoft del tenant (Settings → OAuth) siguen sirviendo para **storage** (OneDrive/SharePoint) | El calendario usa siempre la app del sistema (D2); no tocar el flujo de storage |

### 9.2 P7 — ¿Conservar el token al desconectar?

**Recomendación: borrar el token delegado al desconectar** (conservando los eventos, como decidiste, y el registro `calendar_sync_status` en `paused` con su historial).

| Conservarlo | Borrarlo |
|---|---|
| ✅ "Reconectar" podría reactivar sin login… pero hoy reconectar **ya repite el OAuth** y emite tokens nuevos, así que el token viejo no aporta nada | ✅ **Mínimo privilegio:** "Desconectado" significa que la app ya no puede leer ni escribir el Outlook. Con el token guardado, la app conserva esa capacidad hasta 90 días |
| ❌ Un refresh token vigente es una **credencial de acceso al buzón**. Si se filtran la BD y la `APP_KEY`, o hay un bug como H3, se puede seguir usando | ✅ Coherente con la expectativa del usuario y con protección de datos (dejar de tratar datos cuando se retira el consentimiento) |
| ❌ Es exactamente la causa de que H3 siga escribiendo en Outlook tras desconectar | ✅ Corta también las suscripciones de webhooks (se borran en Graph antes de borrar el token) |

Notas:
- Microsoft no ofrece un endpoint para revocar un refresh token concreto de una app; `revokeSignInSessions` cierra **todas** las sesiones del usuario (desproporcionado). Basta con borrarlo de nuestra BD y, en el perfil, enlazar a `myapps.microsoft.com` para quien quiera retirar el consentimiento.
- Orden al desconectar: borrar suscripciones de webhook en Graph → borrar token → `status=paused`. Los eventos quedan como "copia local" (siguen visibles según D3; ya no se sincronizan).

### 9.3 P10 — ¿Qué son los webhooks?

**Hoy (polling):** cada 15 minutos la app pregunta a Microsoft "¿hay algo nuevo en el calendario de A?". La mayoría de las veces la respuesta es "no". La latencia es de 15 a 30 minutos y se hacen muchas llamadas inútiles.

**Webhooks (notificaciones de cambio de Microsoft Graph):** la app le dice a Microsoft una sola vez "avísame cuando cambie algo en el calendario de A" (una **suscripción**). Cuando A crea, mueve o borra un evento en Outlook, Microsoft envía un aviso a una URL pública de VITE-IT (p. ej. `https://app…/api/webhooks/microsoft/calendar`). La app recibe el aviso y entonces pide los cambios (delta query). Latencia típica: segundos a pocos minutos.

**Lo que implica:**

| Aspecto | Detalle |
|---|---|
| URL pública HTTPS | Microsoft debe poder llegar al servidor. Staging y producción sí; en local hace falta un túnel (p. ej. ngrok) para probar |
| Validación al crear | Al crear la suscripción, Microsoft llama a la URL con un `validationToken` que hay que devolver en < 10 s |
| Seguridad | El endpoint no lleva sesión. Cada aviso se valida con un `clientState` secreto por suscripción; avisos que no coinciden se descartan |
| Caducidad | Las suscripciones a eventos de Outlook caducan en pocos días (máximo ~7 según la documentación actual de Microsoft; verificar al implementar). Hace falta un job que las **renueve** antes de caducar |
| Fiabilidad | Microsoft no garantiza la entrega de todos los avisos. Se mantiene un **polling de respaldo** (p. ej. cada 1-6 h) con delta query para no perder cambios |
| Respuesta rápida | El endpoint debe responder `202` enseguida y procesar en cola (`queue:work` imprescindible → Q4) |
| Ciclo de vida | Suscribirse a avisos de ciclo de vida (`reauthorizationRequired`, `missed`) para renovar o resincronizar |
| Solo en un sentido | Los webhooks cubren **Outlook → app**. **App → Outlook** sigue siendo el push actual (job en cola) |

---

## 10. Requisitos revisados (sustituyen a las [SUPOSICIÓN] de §2)

| ID | Requisito |
|---|---|
| R-D1 | Solo OAuth delegado (`/me`). Se eliminan `getMicrosoftApplicationToken` para calendario, `auto_connected`, `withUser(email)` y `provisionMicrosoftUsers()`. R1 y R4 quedan sustituidos |
| R-D2 | App del sistema con directorio `797758be-…`: authorize, token **y refresh** contra ese directorio (corrige M13/I3) |
| R-D3 | Cada evento tiene visibilidad `public` o `private`. Importados: `sensitivity ∈ {private, confidential}` → `private`. En la app, el dueño puede cambiarla y el cambio viaja a Outlook (`sensitivity`). Los privados solo los ve su dueño (detalle en Q2) |
| R-D4 | Permiso `calendar_sync.connect` (migración, G4) para `redirect`, `callback`, `pull`, `disconnect`, `retry`. Sin permiso → 403. El job y los webhooks ignoran a usuarios que lo hayan perdido |
| R-D5 | Editar o borrar en la app un evento importado → PATCH/DELETE en el Outlook de su dueño con el token del dueño. Evento local asignado a B → push al Outlook de B si B tiene conexión activa |
| R-D6 | Google y Microsoft mutuamente excluyentes: `redirect` del proveedor X devuelve 409 si Y está `active` o `error` |
| R-D7 | Desconectar: borra suscripciones y token; `status=paused`; **ningún** pull ni push posterior (corrige H3); eventos conservados |
| R-D8 | Pull con `/me/calendarView/delta` (ventana `calendar_backfill_months` / `calendar_lookahead_months`, G19): una fila por ocurrencia; `@removed` → soft delete. El `deltaLink` se guarda en `calendar_sync_status.sync_token` (hoy sin uso). Re-base periódica de la ventana (la de `calendarView/delta` es fija al iniciarse) |
| R-D9 | Solo calendario principal |
| R-D10 | Webhooks de Graph + renovación de suscripciones + polling de respaldo (§9.3) |
| R-D12 | Un evento por consultor (M11 aceptado como diseño) |
| R-D13 | Usuarios inactivos o de tenants inactivos: sin pull, push, webhooks ni renovación |
| R-D14 | Cuerpo de Outlook: se pide en HTML, se **sanea en el servidor** (lista blanca de etiquetas; sin scripts, estilos peligrosos, iframes ni imágenes remotas de rastreo) y se guarda truncado de forma segura a **2000 caracteres de texto visible** sin romper etiquetas, con enlace "Ver completo en Outlook" (`webLink`) si se truncó. La vista de detalle lo muestra formateado (tipografía del proyecto, enlaces en pestaña nueva, modo oscuro). Al editar, se edita texto; si el usuario **no** cambió la descripción, el PATCH a Outlook **no** envía `body`, para no destruir el formato original (corrige M9) |
| R-D15 | La zona del perfil (`user_profiles.timezone`) es la referencia: cabecera `Prefer: outlook.timezone` en Graph, eventos all-day calculados en esa zona y `apps/calendar` mostrado en esa zona. Como el valor por defecto es `UTC`, al conectar se pide al usuario confirmar su zona si sigue en `UTC` |

---

## 11. Hallazgos tras las decisiones

| ID | Estado tras D1-D15 |
|---|---|
| H1 | **Se elimina** al quitar el modo aplicación (R-D1) + quitar el permiso de aplicación en Entra (acción manual) |
| H2 | **Se elimina** (R-D1: sin auto-provisión) |
| H3 | **Sigue: corregir** (R-D7) |
| H4 | **Sigue, redefinido** por D3: privados solo para el dueño; públicos visibles; edición según Q2 |
| H5 | **Sigue: corregir. Es el riesgo principal** del modo delegado (I6) |
| H6 | **Se resuelve** con R-D8 + R-D10 |
| M1 | Sigue: corregir (I5) |
| M2 | Sigue: lock por usuario (I8) |
| M3 | Sigue: los errores de push deben reintentar y quedar visibles |
| M4 | **No aplica** (D6) |
| M5 | Sigue: depende de Q3 |
| M6 | Sigue: all-day en la zona del perfil (R-D15) |
| M7 | **Se resuelve** con R-D5 (bidireccional) |
| M8 | Sigue: más relevante con webhooks (respetar `Retry-After`) |
| M9 | Se resuelve con R-D14 |
| M10 | Sigue: "Conectado" solo con token válido |
| M11 | **No aplica** (D12) |
| M12 | Se resuelve en gran parte: backfill y pull pasan a cola (requiere Q4) |
| M13 | **Sube a Alta** (I3) — corregir |
| M14 | Se resuelve con R-D4 |
| B1-B10 | Siguen; se corrigen en la fase que toque el archivo |

---

## 12. Propuesta de implementación

El alcance resultante es un **feature grande** (seguridad OAuth, datos personales, webhooks públicos, cambio de modelo de sincronización). Según `CLAUDE.md`, va en una **spec nueva** (`spec/76_…`), precedida de análisis con los agentes `architect` y `cybersecurity`. Fases propuestas, cada una desplegable por separado:

| Fase | Contenido | Hallazgos |
|---|---|---|
| F0 — Contención (urgente) | Quitar modo aplicación y auto-provisión; desconectar = sin pull/push y borra token; refresh contra el directorio correcto; errores de refresh visibles | H1, H2, H3, M13, M1 |
| F1 — Seguridad OAuth y acceso | Callback ligado a la sesión (H5); permiso `calendar_sync.connect` en migración; exclusión Google/Microsoft; usuarios inactivos | H5, M14, D6, D13 |
| F2 — Pull completo | `calendarView/delta`, ocurrencias, borrados, ventana por fecha, zona del perfil, backfill en cola | H6, M6, M12, R-D15 |
| F3 — Visibilidad y edición bidireccional | Campo `visibility`, filtro en `GET /api/events` y `EventPolicy`, push de ediciones de importados, push al asignado con su token | H4, M5, M7, D3, D5 |
| F4 — Webhooks | Endpoint público, suscripciones, renovación, ciclo de vida, polling de respaldo | D10, M8 |
| F5 — Cuerpo HTML | Saneado, truncado seguro, vista formateada, PATCH sin `body` si no cambió | M9, D14 |
| F6 — Tests y validación | Tests de §6 actualizados a las decisiones + plan manual §4 en staging | DoD |

**Acciones fuera del código (para el responsable de Entra/servidor):**
1. Quitar el permiso de aplicación `Calendars.ReadWrite` y su consentimiento en la app del sistema.
2. Verificar en la app: permisos delegados `Calendars.ReadWrite`, `offline_access` y `User.Read`, con la redirect URI `{APP_URL}/api/calendar-oauth/microsoft/callback` para staging y producción.
3. Configurar `MICROSOFT_TENANT_ID=797758be-f01a-4162-bacd-ecad3ee59316` en staging y producción.
4. Para F4: URL pública HTTPS accesible desde Microsoft.

---

## 13. Preguntas de seguimiento (respondidas el 2026-11-30)

| # | Pregunta | Respuesta | Decisión |
|---|---|---|---|
| Q1 | ¿Todos los usuarios están en el directorio `797758be-…`? | **Sí**, todos tienen cuenta en el mismo directorio | **D16** — La app sigue siendo de un solo inquilino. I2 deja de ser un riesgo. Se mantiene I3: authorize, token **y refresh** contra `797758be-…` |
| Q2 | Privados: ¿nada u "Ocupado"? ¿Quién edita los públicos? | Los demás ven un **bloque "Ocupado" sin detalles**. **Solo el dueño** puede editar | **D17** — Ver R-D17 |
| Q3 | Reasignar un evento importado de A a B | **Crear una copia** | **D18** — Ver R-D18 (con una salvaguarda para reuniones con asistentes) |
| Q4 | ¿`queue:work` en producción? | Hosting compartido (Hostinger): **solo cron jobs**, sin procesos permanentes | **D19** — Ver R-D19 |

### Requisitos derivados

**R-D17 — Visibilidad y edición**
- **Evento privado de A, visto por otro usuario:** la API devuelve solo `id`, `start_date`, `end_date`, `all_day`, `is_private=true` y `title = "Ocupado"` (i18n en el frontend). Sin descripción, ubicación, expediente, asistentes ni `external_id`. El filtrado se hace **en el backend** (`EventResource`/`EventController`), no ocultándolo en la UI.
- **Evento público de A:** los demás lo ven completo, en solo lectura.
- **Edición y borrado** de un evento importado (público o privado): solo su dueño (`assigned_to_id`), y también los admin (bypass `Gate::before`, G25; pendiente de confirmar si deben poder editar el Outlook de otros, ver nota). `EventPolicy::update/delete` → 403 para el resto (hoy solo compara `tenant_id`).
- **UI:** el bloque "Ocupado" no abre el formulario de edición y no se puede arrastrar.
- *Nota:* con el bypass de admin (G25), un admin podría editar el Outlook de un consultor. Si no se desea, `EventPolicy` debe excluir explícitamente a los admin para eventos importados. Se decidirá al redactar la spec de implementación.

**R-D18 — Reasignar un evento importado de A a B ("copia")**
- Requiere que B tenga Outlook conectado. Si no, la reasignación se rechaza con un mensaje claro.
- Se **crea una copia** en el Outlook de B (título, horario, descripción, ubicación y visibilidad; **sin** asistentes ni enlace de Teams, porque no se pueden transferir) y el evento local pasa a apuntar a la copia (`external_id` de B, `assigned_to_id = B`).
- **Original en el Outlook de A:**
  - si A es el único participante, se **borra**;
  - si A es el **organizador de una reunión con asistentes**, **no se borra**: borrarlo enviaría una **cancelación a todos los asistentes**, incluidos clientes externos. Se conserva en A y se avisa en la UI ("La reunión original sigue en el Outlook de A");
  - si A es **asistente** (la reunión la organiza otra persona), no se borra.
- El cambio queda registrado en el activity log.

**R-D19 — Colas en hosting compartido (Hostinger)**
- Un solo cron en Hostinger, **cada minuto**, tipo "Personalizado":
  `/usr/bin/php /home/u938253689/<ruta-de-la-app>/artisan schedule:run >> /dev/null 2>&1`
  (`<ruta-de-la-app>` = carpeta que contiene `artisan`). La opción "PHP" del panel solo admite un archivo, sin argumentos.
- En `routes/console.php`, el scheduler lanza la cola en cada ejecución:
  `Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')->everyMinute()->withoutOverlapping(5);`
  Procesa lo pendiente y termina antes del siguiente minuto. `withoutOverlapping(5)` evita dos workers a la vez y libera el bloqueo a los 5 minutos si un proceso muere.
- **Consecuencias:**
  - el push a Outlook y el procesamiento de los webhooks tienen hasta **1 minuto de latencia**;
  - un job largo (backfill inicial de un buzón grande) debe trocearse por páginas de Graph, encolando la siguiente página, para no superar los 50 s ni los límites de CPU del hosting;
  - el endpoint de webhooks responde `202` al instante y solo encola.
- **Verificar en staging:**
  - que el cron se ejecuta cada minuto (algunos planes compartidos limitan la frecuencia);
  - que `php -v` del cron es ≥ 8.2;
  - que la tabla `jobs` se vacía.
- **Contexto:** esto también explica por qué hoy el push puede no ejecutarse nunca: el scheduler actual no lanza `queue:work` (`routes/console.php`).

### Estado

Sin preguntas abiertas. Siguiente paso: redactar la **spec de implementación** (`spec/76_…`) con las fases F0-F6 de §12, incorporando D16-D19, precedida del análisis `architect` + `cybersecurity` que exige `CLAUDE.md` para features grandes con datos personales y credenciales.
