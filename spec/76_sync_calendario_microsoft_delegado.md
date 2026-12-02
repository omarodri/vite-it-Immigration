---
tipo: spec
numero: 76
modulo: Calendario y Eventos
dominio: CAL/AUTH
estado: PART
tags: [spec, calendario, microsoft, oauth, webhooks, seguridad, privacidad]
relacionados:
  - "[[73_validacion_sync_calendario_microsoft|Spec 73]]"
  - "[[62_sincronizacion_calendarios_externos|Spec 62]]"
  - "[[45_sincronizacion_calendarios_externos|Spec 45]]"
---

# [[76_sync_calendario_microsoft_delegado|Spec 76]] — Sincronización de calendario con Microsoft: modo delegado, privacidad, delta, push bidireccional y webhooks

| Campo | Valor |
|---|---|
| Tipo | **Feature grande** (seguridad OAuth, datos personales, endpoint público, cambio del modelo de sincronización). Se implementa **por fases**, cada una desplegable por separado |
| Fecha | 2026-11-30 |
| Origen | [Spec 73](73_validacion_sync_calendario_microsoft.md): hallazgos H1-H6, M1-M14, B1-B10 y decisiones D1-D19 del usuario |
| Análisis previos | Agentes `architect` y `cybersecurity` (2026-11-30), integrados en esta spec. Los hallazgos nuevos de esos análisis se identifican como **N1-N17** (§2) |
| Requisitos de seguridad | **SEC-1…SEC-40** (§5), cada uno con su test |
| Esfuerzo estimado | 6-8 sesiones. Mayor riesgo técnico: F2 (pull delta) y F3b (push bidireccional) |
| Estado | **PART** — aprobada el 2026-12-01; **F0 implementada**. Siguiente: F1. Decisiones E1-E7 en §11 |

---

## 1. Objetivo y alcance

Dejar la sincronización `apps/calendar` ↔ Microsoft Outlook **segura, privada y completa**, con las decisiones D1-D19 de la Spec 73:

| Decisión | Resumen |
|---|---|
| D1 | Solo OAuth **delegado** (`/me`). Se eliminan el modo aplicación y la auto-provisión |
| D2 / D16 | App Entra **del sistema**, de un solo inquilino, directorio `5dcfcd60-c5f5-446f-9df2-078baa854656` (todos los usuarios están en él) |
| D3 / D17 | Visibilidad por evento: los privados se muestran a los demás como **"Ocupado"** sin detalles; **solo el dueño edita** |
| D4 | Permiso nuevo `calendar_sync.connect` en una migración |
| D5 | Sincronización **bidireccional**; un evento asignado a otro consultor se escribe en el Outlook de **ese** consultor, con su token |
| D6 | Google y Microsoft **mutuamente excluyentes** |
| D7 | Al desconectar no se borran eventos; **sí se borra el token** (recomendación de §9.2 de la Spec 73) |
| D8 / D9 | `calendarView/delta`: todas las ocurrencias, borrados reflejados, solo el calendario principal |
| D10 | Webhooks de Graph + renovación + sondeo de respaldo |
| D12 | Un evento por consultor (sin deduplicar reuniones) |
| D13 | Sin usuarios ni despachos inactivos |
| D14 | Cuerpo HTML saneado, límite de 2000 caracteres, vista formateada |
| D15 | Zona horaria del perfil (`user_profiles.timezone`) |
| D18 | Reasignar un importado = copia en B + borrado condicional en A |
| D19 | Hostinger compartido: `queue:work` lanzado por el scheduler cada minuto |

**Fuera de alcance:**
- calendarios secundarios o compartidos;
- deduplicar reuniones;
- edición bidireccional de eventos de **Google**: los importados de Google quedan en **solo lectura** (E7); la escritura bidireccional se registra como deuda técnica **DT-23**;
- ventana por fecha de evento y `syncToken` para Google;
- autenticación del cliente con certificado.

---

## 2. Hallazgos nuevos de los análisis (además de la Spec 73)

| ID | Sev. | Hallazgo | Ubicación | Fase |
|---|---|---|---|---|
| N1 | **A** | `clone` solo comprueba `create`, no `view`: clonar un evento privado ajeno devuelve título, descripción y ubicación. Además `replicate()` copia `external_id`, `sync_source` y `external_etag`, así que la copia apunta al evento de Outlook del dueño (un PATCH o DELETE posterior modificaría el Outlook de otro) | `EventController.php:136-150` | F3a |
| N2 | **A** | La búsqueda global consulta `title` y `description` de **todos** los eventos del despacho, y la caché `search.{tenant}.md5(q)` se comparte entre usuarios | `GlobalSearchService.php:27, 106-115` | F3a |
| N3 | **A** | `Gate::before` deja pasar a `admin` y `super-admin` antes de consultar `EventPolicy`, así que "solo el dueño edita" no se aplica a esos roles. Además `TenantScope` no filtra para `super-admin` | `AuthServiceProvider.php:57-62`; `Models/Scopes/TenantScope.php` | F3a |
| N4 | **A** | Authorize, canje y refresh usan las credenciales Microsoft **del despacho** (`ms_client_id`) si existen, y solo como respaldo las del sistema: un despacho con OneDrive o SharePoint propio conectaría el calendario con su propia app (incumple D2). El refresh `/common` se comparte con storage | `OAuthCredentialService.php:32-55`; `UserCalendarOAuthController.php:44,120`; `OAuthTokenService.php:139,404` | F0 |
| N5 | M | `config/session.php:49` fija `'encrypt' => false` e ignora `SESSION_ENCRYPT` | `config/session.php:49` | F1 |
| N6 | M | CSP: `img-src https:` admite píxeles de rastreo; `connect-src` incluye hosts de Microsoft que el SPA no necesita; `wss://…:5173` también en producción | `SecurityHeaders.php:50-51` | F5 |
| N7 | M | El `sanitizeHtml` del frontend permite `style`, `img[src]`, `svg`, `id` y `target` sin `rel`; no sirve para cuerpos de Outlook | `resources/js/src/utils/sanitize.ts:9-12` | F5 |
| N8 | M | `index` acepta `?assigned_to_id=` y `case_id`: permitiría enumerar la agenda de un consultor si el filtrado de privados no se hace en el backend | `EventController.php:27-32` | F3a |
| N9 | M | `StoreEventRequest` acepta como `assigned_to_id` a cualquier usuario activo del despacho: con D5 se podría escribir en el Outlook de cualquiera que haya conectado su calendario | `StoreEventRequest.php:22-28` | F3b |
| N10 | M | Fecha de fin de los eventos de todo el día inconsistente: los locales y los de Google la guardan incluida; los de Microsoft, excluida. `EventResource` no suma un día para FullCalendar | `EventFormModal.vue:503-508`; `GoogleCalendarService.php:137`; `MicrosoftCalendarService.php:153`; `EventResource.php:21-23` | F2 |
| N11 | M | Los permisos `events.*` solo están en `RolePermissionSeeder` (G4). `EventPolicy::viewAny` devuelve `true` y `/apps/calendar` no tiene `permission`: cualquier rol, incluido `cliente`, puede llamar a `GET /api/events` | `RolePermissionSeeder.php:91-94`; `EventPolicy.php`; `router/index.ts` | F1 |
| N12 | M | El scheduler no lanza `queue:work`, así que en Hostinger el push **no se ejecuta nunca**. En local `QUEUE_CONNECTION=sync`: el push corre dentro de la petición y una excepción de Graph devuelve 500 con el evento ya guardado | `routes/console.php`; `.env` | F0 |
| N13 | M | Las escrituras del pull usan `restore()`/`delete()` sin `Quietly` y disparan el observer | `CalendarSyncService.php:148,160` | F2 |
| N14 | M | `calendar_sync_status.sync_token` es VARCHAR(255), demasiado corto para un `deltaLink` | migración `2026_04_16_000003` | F2 |
| N15 | B | `external_id` es `utf8mb4_unicode_ci`, pero los ids de Graph distinguen mayúsculas, y los de ocurrencias superan los 255 caracteres | migración de `events` | F2 |
| N16 | B | `config/app.php` no tiene `previous_keys`: no se puede rotar `APP_KEY` sin perder los tokens ni la bóveda IRCC (Spec 60) | `config/app.php` | F1 |
| N17 | B | Datos de la BD local: 3 `calendar_sync_status` de Microsoft creados por auto-provisión (`active`, sin token, sin pull) y 0 eventos importados. **Producción no se ha revisado** | — | F0 |

---

## 3. Arquitectura objetivo

```
                ┌──────────── users/profile (CalendarConnections.vue) ────────────┐
                │ POST /api/calendar-oauth/microsoft/authorize  (CSRF + permiso)  │
                └───────────────┬─────────────────────────────────────────────────┘
                                │ state+nonce+PKCE en la SESIÓN del usuario
                                ▼
   Entra ID (5dcfcd60-…)  ── GET callback (middleware web + auth + sesión única) ──►
        token delegado cifrado + oid/upn/tid ──► calendar_sync_status (active)
                                │
    ┌───────────────────────────┼──────────────────────────────────────────────┐
    │ PULL                      │ PUSH                          │ WEBHOOKS     │
    │ DispatchCalendarSyncJob   │ EventSyncObserver             │ POST /api/webhooks/microsoft/calendar
    │  (scheduler 15 min,       │  → ReconcileEventPushJob      │  validationToken / clientState (HMAC)
    │   webhook, bajo demanda)  │  token del buzón destino      │  → RunMicrosoftDeltaJob (único/usuario)
    │ → RunMicrosoftDeltaJob    │  transactionId + If-Match     │ Renovación diaria + lifecycle
    │  /me/calendarView/delta   │  payload en lista blanca      │
    │  troceado (<30 s/job)     │                               │
    └───────────────┬───────────┴───────────────┬───────────────┴──────────────┘
                    ▼                           ▼
             events (is_private, external_owner_id, …)  ◄── EventAccess / EventPolicy
                    ▼
     GET /api/events → EventResource (privado ajeno = bloque "Ocupado")
                    ▼
     apps/calendar.vue (zona del perfil con luxon; can.* por evento)

Hostinger: cron cada minuto → schedule:run → … → queue:work --stop-when-empty --max-time=50 (último)
```

---

## 4. Modelo de datos

### 4.1 `events` (F2; `is_private` se adelanta a F3a)

| Columna | Tipo | Uso |
|---|---|---|
| `is_private` | bool, default 0 | D3/D17. Pull: `sensitivity ∈ {private, confidential}` → true. Push: true → `private`, false → `normal` |
| `external_provider` | enum(`google`,`microsoft`) null | Proveedor donde vive `external_id` (`sync_source` sigue indicando el origen) |
| `external_owner_id` | FK `users`, `nullOnDelete` | Buzón donde vive `external_id`. Sustituye a `synced_by_user_id` (se rellena desde ella y se borra en F6) |
| `external_id` | VARCHAR(512) `ascii_bin` | N15 |
| `external_ical_uid` | VARCHAR(255) null | Diagnóstico y reasignación (sin deduplicar, D12) |
| `external_type` | enum(`singleInstance`,`occurrence`,`exception`) null | NULL = filas antiguas importadas con `/events` |
| `external_series_master_id` | VARCHAR(512) null | Ocurrencias y excepciones |
| `original_start` | datetime null | Ocurrencias y excepciones |
| `external_is_organizer` | bool null | Regla R-D18 y edición restringida |
| `external_attendee_count` | smallint null | Idem. **No** se guardan emails de asistentes (minimización) |
| `external_web_link` | VARCHAR(1024) null | "Ver completo en Outlook" (solo dominios de Outlook) |
| `sync_transaction_id` | CHAR(36) null | `transactionId` del POST a Graph: creación idempotente y anti-eco |
| `sync_generation` | int unsigned null | Barrido de borrados al re-basar la ventana |
| `push_status` | enum(`pending`,`synced`,`failed`,`skipped_no_connection`,`conflict`) null | Errores de push visibles (M3) |
| `push_error` | VARCHAR(500) null | Código del error, sin cuerpos de Graph (SEC-15) |
| `pending_push_fields` | JSON null | PATCH solo de lo que cambió (no reenviar `body`, R-D14) |
| `description_html` | TEXT null | D14: HTML **ya saneado**. `description` pasa a texto plano editable (máximo 2000) |
| `description_truncated` | bool, default 0 | Mostrar "Ver completo en Outlook" |
| `sync_detached_at` | datetime null | Eventos que quedaron como copia local tras desconectar (D7) |

**Índices:**
- Único `events_ext_unique (tenant_id, external_owner_id, external_provider, external_id)`. Los NULL no chocan, así que los eventos locales no generan conflicto.
- `(external_owner_id, external_provider, start_date)` para el barrido; `(external_owner_id, sync_transaction_id)`.
- Se elimina `events_sync_source_external_id_index`, que no sostiene ninguna FK.
- **G2:** no tocar `events_tenant_id_start_date_index` ni `events_tenant_id_created_by_index`, que probablemente sostienen la FK `tenant_id`.

### 4.2 `calendar_sync_status` (F0 / F1 / F2)

| Columna | Fase | Uso |
|---|---|---|
| `status` + `reauth_required` | F0 | `MODIFY` del enum (sin FK implicada) |
| `last_error_code` VARCHAR(50) | F0 | Código enumerado para la UI (sin mensajes de excepción, B6) |
| `account_oid`, `account_upn`, `account_tid` | F1 | Cuenta Microsoft conectada (I7). Unicidad de `oid` por proveedor, comprobada en el servicio (MySQL no tiene índices únicos parciales) |
| `consented_at`, `consent_version` | F1 | SEC-39 |
| `accept_assigned_push` bool default 1 | F3b | E4: el destinatario puede desactivar que otros escriban en su Outlook |
| `delta_link` TEXT, `delta_cursor` TEXT | F2 | N14. `sync_token` se borra en F6 |
| `sync_phase` enum(`idle`,`initial`,`incremental`,`rebasing`) | F2 | |
| `window_start`, `window_end` date; `sync_generation` int | F2 | Ventana fija por cadena delta |
| `rebased_at`, `last_delta_at`, `delta_requested_at`, `retry_after_until` | F2 | |
| índice `(status, last_delta_at)` | F2 | Sondeo |

Se mantienen `unique(user_id, provider)` e `index(tenant_id, status)`.

### 4.3 Tabla nueva `calendar_subscriptions` (F4)

| Columna | Detalle |
|---|---|
| `id`, `tenant_id` (FK + `BelongsToTenant`), `user_id` FK, `calendar_sync_status_id` FK cascade | |
| `provider` | `microsoft` |
| `subscription_id` | VARCHAR(64) **unique**. El webhook busca con `withoutGlobalScopes()` y filtro explícito, y de ahí toma el despacho |
| `resource` | `me/events` |
| `client_state_hash` | CHAR(64) = HMAC-SHA256 del `clientState` con una clave derivada de `APP_KEY`. **Nunca** el secreto en claro |
| `expires_at` (indexado), `status`, `last_notification_at`, timestamps | |

### 4.4 Orden de migraciones

1. **F0, datos:** pasar a `paused` las filas de Microsoft sin token delegado (auto-provisión). Pasar a `reauth_required` y borrar los tokens de calendario obtenidos con la app de un despacho o cuyo `tid` ≠ `5dcfcd60-…`. Los eventos importados sin consentimiento se borran según E5 (`calendar:purge-unconsented`).
2. **F1:** permisos `calendar_sync.connect` y `events.*` con `firstOrCreate` y asignación por rol (G4, N11). Columnas de cuenta y consentimiento. `forgetCachedPermissions()`.
3. **F1, datos D6:** si un usuario tiene Google y Microsoft `active`, pausar el menos reciente.
4. **F3a:** `events.is_private`.
5. **F2:** resto de columnas de `events` y `calendar_sync_status`.
6. **F4:** `calendar_subscriptions`.
7. **F6:** borrar `sync_token` y `synced_by_user_id`.

---

## 5. Requisitos de seguridad (SEC)

| ID | Requisito | Verificación | Fase |
|---|---|---|---|
| SEC-1 | Sin modo aplicación: no hay `client_credentials` para calendario, ni `/users/{email}`, ni `auto_connected`, ni auto-provisión | `Http::assertNotSent` a `grant_type=client_credentials`; T-J2; grep en CI sin `withUser(` | F0 |
| SEC-2 | Authorize, token y refresh **de calendario** usan las credenciales del sistema y el directorio `5dcfcd60-…`, nunca `common` ni la app del despacho; storage no cambia | `Http::assertSent` sobre las tres URLs; despacho con `ms_client_id` propio → se usa la app del sistema | F0 |
| SEC-3 | El inicio del flujo es `POST …/authorize` con CSRF de Sanctum y `permission:calendar_sync.connect` | Sin permiso → 403; sin XSRF → 419 | F1 |
| SEC-4 | `state`, `nonce` y `code_verifier` van en la **sesión** del iniciador, son de un solo uso y caducan en 10 min | T-H5-1…4 | F1 |
| SEC-5 | PKCE S256 obligatorio | T-H5-5 | F1 |
| SEC-6 | El callback exige sesión web autenticada, el mismo `user_id` y la sesión vigente (sesión única) | T-H5-2, T-H5-8 | F1 |
| SEC-7 | Se valida el `id_token`: `aud`, `tid`, `nonce`, `exp`; `oid` único por proveedor | T-H5-6, T-H5-7 | F1 |
| SEC-8 | La cuenta Microsoft vinculada se muestra en el perfil y debe coincidir con `users.email`; si no, se **bloquea** (E3) | T-H5-11: UPN distinto → sin token y con `calendar_error=account_mismatch` | F1 |
| SEC-9 | Los errores del callback se mapean a códigos enumerados, sin reflejar `error_description` | T-H5-9 | F1 |
| SEC-10 | El callback no guarda tokens si el usuario o el despacho están inactivos, o si el otro proveedor está conectado | 3 casos → sin token y con error | F1 |
| SEC-11 | Tokens cifrados en la BD y ausentes de cualquier JSON | T-U9 + `assertJsonMissing` en `status` | F0 |
| SEC-12 | Lock de refresh **por token**, con `block(10)` y relectura posterior | 2 usuarios del mismo despacho expirados → 2 refresh correctos | F0 |
| SEC-13 | `invalid_grant` / `interaction_required` → `reauth_required`, token y suscripciones borrados, sin reintentos en bucle | T-U12 ampliado | F0 |
| SEC-14 | Desconectar borra las suscripciones (en Graph y en local) y el token; después no hay push ni pull | T-U15 + `Http::assertNothingSent` | F0 (F4 suscripciones) |
| SEC-15 | Los logs no contienen tokens, `code`, `code_verifier`, `clientState` ni cuerpos de Graph o del webhook; `retry` no devuelve mensajes de excepción | `Log::spy` con regex; `retry` → `assertJsonMissingPath('message')` | F0 |
| SEC-16 | El webhook responde a `validationToken` con `text/plain`, sin otra lógica, y rechaza más de 1024 caracteres | Cabecera y cuerpo idénticos; token largo → 400 | F4 |
| SEC-17 | Webhook: `subscriptionId` desconocido, `clientState` incorrecto, `tenantId` ajeno o usuario inactivo → 202 sin despachar nada | `Bus::fake` → `assertNothingDispatched` | F4 |
| SEC-18 | `clientState` guardado solo como HMAC y comparado con `hash_equals` | Columna ≠ valor en claro | F4 |
| SEC-19 | El webhook **nunca** usa `resource` ni `@odata.id` del payload; solo despacha `RunMicrosoftDeltaJob` del dueño de la suscripción, único por usuario | Payload con `resource` ajeno → job del dueño; 50 notificaciones → 1 job | F4 |
| SEC-20 | Payload > 256 KB → 413; más de 100 elementos → 400; limitador dedicado (`graph-webhook`) | Feature | F4 |
| SEC-21 | Lifecycle (`reauthorizationRequired`, `subscriptionRemoved`, `missed`) validado con `clientState` y con la acción correcta | 3 casos | F4 |
| SEC-22 | Suscripciones sin `includeResourceData`, renovadas desde el scheduler y borradas al desactivar el usuario o el despacho o al perder el permiso | Job de renovación + listener | F4 |
| SEC-23 | Un privado ajeno expone solo `id`, `start`, `end`, `allDay`, `is_private`, `owner_id` y `can.*` en `index`, `show` y el dashboard | `assertJsonMissing` del título, descripción, ubicación, `case_id`, `client_name` y `external_id` | F3a |
| SEC-24 | La búsqueda global excluye los privados ajenos y su caché es por usuario | B busca una palabra del privado de A → 0 resultados | F3a |
| SEC-25 | `clone` exige ver los detalles y pone a null `external_*` y `sync_*` (`sync_source=local`) | B clona el privado de A → 403; la copia no tiene `external_id` | F3a |
| SEC-26 | `update`/`delete`/`reschedule` de un importado: solo su dueño, **sin** bypass de admin (E1). Excepción en `Gate::before` para `Event` | Consultor B → 403; admin → 403; dueño → 200; otro despacho → 404 | F3a |
| SEC-27 | Push al buzón de otro: requiere `events.assign_others` (E4: admin, consultor, apoyo), destinatario activo, conectado y con `accept_assigned_push = true` | Un caso por condición, con `Bus::fake`/`Http::fake` | F3b |
| SEC-28 | El payload de push a Graph nunca contiene `attendees`, `isOnlineMeeting` ni `responseRequested`; el body siempre es `text` | Inspeccionar el JSON en `Http::assertSent` | F3b |
| SEC-29 | PATCH o DELETE en Graph solo si `external_owner_id` es el usuario cuyo token se usa | Si no coinciden → sin HTTP y con error registrado | F3b |
| SEC-30 | `external_*`, `sync_*` y `is_private` de un evento ajeno no se pueden asignar desde el request | Enviarlos en POST/PUT → se ignoran | F3a |
| SEC-31 | Límite de eventos asignados a terceros (30/h por actor) | El 31.º → 429 | F3b |
| SEC-32 | El activity log registra cada push o borrado cruzado sin el contenido de los privados | La entrada tiene actor y destinatario, sin título | F3b |
| SEC-33 | El HTML de Outlook se sanea en el servidor (§7 F5): sin imágenes, `style` ni esquemas peligrosos; enlaces con `rel="noopener noreferrer nofollow"` y `target="_blank"` | Fixtures: `<script>`, `<img src=https://tracker>`, `javascript:`, `<!--[if mso]>`, `style=expression`, `<svg onload>` | F5 |
| SEC-34 | Truncado a 2000 caracteres visibles con HTML válido y vuelto a sanear; `webLink` solo de dominios de Outlook | Unit | F5 |
| SEC-35 | El frontend usa `v-html` solo con `description_html`, pasado además por DOMPurify con una configuración estricta propia | Test de componente: `<img onerror>` no ejecuta nada | F5 |
| SEC-36 | CSP endurecida: `img-src` sin `https:` genérico, `connect-src` sin hosts de Microsoft, `:5173` solo en local, `frame-ancestors 'self'` | `assertHeader` de la CSP | F5 |
| SEC-37 | `config/session.php` respeta `SESSION_ENCRYPT` (por defecto `true`) | La tabla `sessions` guarda el payload cifrado | F1 |
| SEC-38 | `APP_PREVIOUS_KEYS` está soportado | Manual: rotar `APP_KEY` en staging y que los tokens se sigan leyendo | F1 |
| SEC-39 | Consentimiento guardado (`consented_at`, `consent_version`), con una pantalla previa que explica qué se lee y escribe, quién ve qué y cómo revocarlo | Feature | F1 |
| SEC-40 | Usuarios o despachos inactivos: sin pull, push, webhooks ni renovación (D13) | Un test por cada vía | F0-F4 |

---

## 6. Diseño por componente

### 6.1 OAuth delegado y vinculación (F0 + F1)

- **Credenciales (F0, N4).** Clase nueva `CalendarOAuthCredentials`: solo `config('services.microsoft.*')` y el directorio fijo. `OAuthTokenService::refreshMicrosoftToken` usa el endpoint según `purpose`: calendario → `5dcfcd60-…`; storage → sin cambios.
- **Se elimina (F0):**
  - el modo aplicación en `redirect` (`UserCalendarOAuthController.php:58-66`) y en `resolveServiceAndToken` (`CalendarSyncService.php:222-227`);
  - `withUser()`;
  - `getMicrosoftApplicationToken` para calendario;
  - `provisionMicrosoftUsers()` (`PullCalendarEventsJob.php:27,61-81`);
  - la autoalta en `pull()` (`:315-323`).
- **Inicio (F1).** `POST /api/calendar-oauth/{provider}/authorize` (sustituye al `GET …/redirect`), dentro de `auth:sanctum + tenant + ensure.single.session` y con `permission:calendar_sync.connect`. Pasos:
  1. Comprueba que el usuario y el despacho están activos, y que el otro proveedor no está `active` ni `error` (si lo está, 409).
  2. Genera `state` (64), `nonce` (32) y `code_verifier`, y los guarda en `session('calendar_oauth')` junto con `user_id`, `session_id`, `provider` y `exp` (10 min).
  3. Construye la URL con `code_challenge` S256, `scope=openid profile offline_access User.Read Calendars.ReadWrite`, `nonce`, `prompt=select_account` y `login_hint`.
  4. Devuelve `{url}`.
- **Callback (F1, H5).** Misma URL que hoy (`/api/calendar-oauth/microsoft/callback`, sin cambiar la redirect URI en Entra), pero con el grupo de middleware **`web`**, `auth:web` y `ensure.single.session`. Con `same_site=lax`, la cookie de sesión llega en la redirección GET desde Microsoft. Se mantiene `response_mode=query`. Pasos:
  1. `session()->pull('calendar_oauth')`: un solo uso, siempre.
  2. Comprueba `hash_equals(state)`, `user_id === Auth::id()`, sesión vigente y que no haya expirado.
  3. Canjea el código con `code_verifier`.
  4. Valida el `id_token` (`aud`, `tid`, `nonce`, `exp`) y extrae `oid` y `preferred_username`. Rechaza el `oid` si ya está vinculado a otro usuario. Comprueba el `scope` devuelto.
  5. Si la cuenta no coincide con `users.email` → bloquear (E3).
  6. Guarda el token, la cuenta y el consentimiento, y **encola** el backfill (M12).
  7. Redirige a `/users/profile?calendar=connected` o `?calendar_error=<código>`. El frontend limpia el query param (B5).
  - *Alternativa descartada:* mover el callback a `routes/web.php` con una URI nueva. Es equivalente en seguridad, pero obliga a cambiar la redirect URI en Entra y a coordinar el despliegue.
- **Desconectar (F0).** Orden: borrar suscripciones (desde F4) → borrar el token → `status=paused` y `sync_detached_at` en los eventos del usuario. `getConnectedProviders()` y `pull()` solo consideran `active` (H3).
- **Errores de token (F0).** `refresh` lanza `CalendarReauthRequired` con un código, en vez de devolver `null` (M1). `reauth_required` borra el token y el perfil muestra "Reconectar". Lock `oauth_refresh:{token_id}` con `block(10)` y relectura (M2). En producción hay que confirmar que existe la tabla `cache_locks`.
- **Estado (F0, M10).** `connected` solo si hay token utilizable. `retry` devuelve un código, no `getMessage()` (B6).

### 6.2 Pull con delta (F2)

- **Interfaz.** `CalendarReader::fetchChanges(SyncCursor, SyncWindow): ChangePage`, con `items`, `removedIds`, `nextCursor` y `deltaLink`. `CalendarWriter` con `create`, `update`, `delete`, que devuelven un `WriteResult` tipado o lanzan `GraphThrottled`, `GraphAuth`, `GraphNotFound`, `GraphConflict` (412) o `GraphPermanent`.
- **Jobs:**
  - `DispatchCalendarSyncJob`: lo lanzan el scheduler (respaldo cada 15 min hasta comprobar los webhooks; luego 60), el webhook y la petición bajo demanda. Solo reparte: un `RunMicrosoftDeltaJob($statusId)` por cada `active` de usuario y despacho activos con permiso.
  - `RunMicrosoftDeltaJob`: `ShouldBeUnique` (`uniqueFor` 120) + `WithoutOverlapping("calsync:{id}")`. Presupuesto interno de unos 30 s con `microtime`, sin fiarse de `$timeout` porque quizá no haya `pcntl`. Al agotarlo guarda `delta_cursor` y se vuelve a despachar.
- **Petición.** `GET /me/calendarView/delta?startDateTime&endDateTime` con las cabeceras:
  - `Prefer: outlook.timezone="<id de Windows>"` (`IntlTimeZone::getWindowsID` desde `user_profiles.timezone`);
  - `odata.maxpagesize=50`;
  - `outlook.body-content-type="html"`.

  Sin `$select` (delta no lo admite): la minimización se hace en `normalizeEvent()` antes de guardar.
- **Ventana.** `[hoy − backfill, hoy + lookahead]` (G19), fija durante la cadena. Se re-basa cuando `window_end < hoy + lookahead − 30 d` o una vez al mes:
  1. abre una cadena nueva con `sync_generation + 1`;
  2. al llegar el `deltaLink` final, borra (soft) los eventos del mismo dueño y proveedor dentro de la ventana que tengan una generación anterior.

  Un `410` o `syncStateNotFound` provoca una resincronización completa.
- **Elementos:**
  - `@removed`, o `isCancelled` → `deleteQuietly()`, salvo que haya un push local pendiente.
  - Ocurrencias y excepciones → filas propias; el series master no aparece.
  - `@odata.etag` igual a `external_etag` → se ignora (eco).
  - Upsert por `(tenant, owner, provider, external_id)` con `withTrashed`; si no aparece, por `sync_transaction_id`.
  - Los campos en `pending_push_fields` ganan a los de Outlook hasta que se suban.
  - **Todas las escrituras con `*Quietly`** (N13).
- **Todo el día (N10, M6).** En la BD el fin se guarda **incluido**. Graph → `end − 1 día`. `EventResource` suma un día para FullCalendar. Al subir: `start = fecha T00:00`, `end = fin + 1 día T00:00`, en la zona de Windows del **dueño del buzón**.
- **Borrados en Outlook de eventos ligados a un expediente (D8).** Van a la papelera (recuperables 30 días) y se registran en el activity log. Restaurarlos desde la papelera los vuelve a subir: hay que añadir un manejador `restored` en el observer.
- **Google (D6).** Se adapta a la interfaz conservando su mecanismo (`updatedMin`, `singleEvents`, `showDeleted`), que ya trae ocurrencias y borrados. Le llegan los arreglos comunes (`paused`, errores, zona). Los importados de Google quedan en solo lectura (E7, DT-23).
- **Datos antiguos.**
  - Las instancias únicas tienen el mismo id en calendarView y no pierden `case_id`.
  - Los series master importados con `/events` (`external_type IS NULL`) se barren en la primera sync, fuera de la ventana.
  - **Antes de F2**, contar en producción los masters con `case_id`.

### 6.3 Visibilidad y autorización (F3a)

- **Servicio `EventAccess`:**
  - `owner(event)`: si el evento es importado o sincronizado, `external_owner_id`; si es local, `assigned_to_id ?? created_by`.
  - `canSeeDetails`: no privado, o el usuario es el dueño; para un local, el creador **y** el asignado (E2).
  - `canModify`: importado de Microsoft → solo `external_owner_id`; importado de Google → nadie salvo los campos locales (E7); local público → dueño, creador o quien tenga `events.update`; local privado → creador y asignado (E2). `canDelete` de una reunión en la que el dueño es asistente → `false` (E6).
  - `EventPolicy::view/update/delete/reschedule/clone` usa `EventAccess`; `viewAny` exige `events.view` (N11).
- **Gate::before (N3, E1).** Para las abilities de `Event` devuelve `null`, de modo que la policy decide también para `admin` y `super-admin`: ven los privados ajenos como "Ocupado" y no editan importados de otro buzón. Se documenta como excepción en G25.
- **Respuesta "Ocupado" (SEC-23).** `EventResource` devuelve una versión redactada: `title = null` (el frontend lo traduce como "Ocupado"), `owner_id`, `can: {view_details, edit, delete}`. `show` de un privado ajeno devuelve 200 redactado; update y delete, 403; otro despacho, 404 (G15).
- **Superficies (N1, N2, N8):**
  - `index` y `show`: Resource redactado.
  - `clone`: `authorize('viewDetails')` y limpieza de `external_*`/`sync_*`.
  - `GlobalSearchService`: `is_private = 0 OR owner = me` en el WHERE y el usuario en la clave de caché.
  - `ImportantDateAlertController.php:127`: solo enlazar eventos con detalles visibles.
  - Dashboard: ya filtra por el propio usuario.
  - `scopeInDateRange` por solapamiento (B8).
  - `Event` sin `LogsActivity` sobre contenido de privados.
- **Frontend:**
  - el calendario usa `can.*`; el bloque "Ocupado" no abre el modal y no se arrastra; `eventAllow` usa `can.edit`;
  - selector "Privado" en `EventFormModal` (solo lo ve el dueño);
  - `meta.permission: 'events.view'` en `/apps/calendar`.

### 6.4 Push bidireccional (F3b)

- **Un solo job que concilia el estado.** `ReconcileEventPushJob($eventId, $changedFields, $previousOwnerId)`, `ShouldBeUnique` por evento + `WithoutOverlapping`. Lee el estado **actual** del evento (incluido si está en la papelera) y decide crear, actualizar, borrar o mover. Lleva datos sueltos por si el evento se borra definitivamente. Sustituye a `SyncEventToCalendarJob`.
- **Token del buzón:**
  - local → `assigned_to_id ?? created_by`, si su Microsoft está `active`; si no, `skipped_no_connection` y la UI avisa (I1);
  - importado o ya subido → `external_owner_id`, `PATCH` de `pending_push_fields` con `If-Match`. Un 412 → delta + `conflict` + aviso.
- **Organizador o asistente.** Si `external_is_organizer = false`, solo se editan `is_private` y los campos locales (`case_id`, `category`); el FormRequest bloquea título, horario y ubicación. Borrar desde la app una reunión: organizador con asistentes → confirmación explícita ("se enviará una cancelación a N asistentes"); asistente → 403 (E6).
- **Reasignación:**
  - local ya subido, de A a B → crear en B (`transactionId` nuevo) + borrar en A;
  - importado, de A a B (R-D18) → B conectado (si no, 422); crear una copia en B sin asistentes; borrar en A solo si `external_is_organizer && attendee_count == 0`; si no, el original queda en A (el siguiente delta lo vuelve a importar como de A, coherente con D12) y la UI lo avisa; activity log.
- **Payload (SEC-28):** lista blanca `subject`, `body{contentType:text}`, `start`, `end`, `isAllDay`, `location.displayName`, `sensitivity`, `categories:["VITE-IT"]`, `transactionId`. Si el actor ≠ dueño del buzón, pie "Creado por {actor} desde VITE-IT".
- **Controles al escribir en el buzón de otro (N9, SEC-27, SEC-31, SEC-32):** mismo despacho, `events.assign_others`, destinatario activo y conectado, `accept_assigned_push = true` (E4), límite de 30/h, activity log.
- **Anti-loop (sustituye a G8).** Se elimina `CalendarSyncService::$isPulling`:
  - el pull no dispara el observer porque escribe con `*Quietly`;
  - el observer (G7) despacha para cualquier evento con `getChanges()` y `getOriginal('assigned_to_id')`;
  - el eco se descarta por etag o `transactionId`.
- **Errores (M3, M8):**
  - 429, 503 o 504 → `release(Retry-After)`, sin contar para el circuit breaker, con `retryUntil(+24 h)` y `maxExceptions=5`;
  - `invalid_grant` → `reauth_required`;
  - 404 en PATCH → recrear si era local, borrar en local si era importado;
  - 400 → `failed` + `push_error`.

### 6.5 Webhooks (F4)

- **Endpoints.** `POST /api/webhooks/microsoft/calendar` y `/lifecycle`, fuera de `auth`, `tenant` y `throttle:api`, con un limitador propio `graph-webhook` (600/min global, 120/min por IP) y un middleware de tamaño (256 KB, 100 elementos).
  - `validationToken` → 200 `text/plain` con el token, sin consultar la BD.
  - Notificación válida → `delta_requested_at` + `RunMicrosoftDeltaJob` (único por usuario) → 202 en milisegundos.
  - Inválida → 202 sin hacer nada (no da pistas sobre qué suscripciones existen).
  - Solo se registra el `subscriptionId` truncado y el motivo.
- **Suscripción:**
  - `resource=me/events` (calendarView no admite suscripciones), `changeType=created,updated,deleted`, sin `includeResourceData`, `lifecycleNotificationUrl`;
  - `expirationDateTime` de unos 6,5 días (verificar el máximo vigente para Outlook);
  - `clientState` de 32 bytes aleatorios; en la BD solo se guarda su HMAC;
  - se crea en un job después de la primera sync.
- **Renovación.** Job diario: PATCH de las que caducan en menos de 48 h; si da 404, la recrea. Omite inactivos y usuarios sin permiso.
- **Ciclo de vida:** `reauthorizationRequired` → reautorizar (con `invalid_grant` → `reauth_required`); `subscriptionRemoved` → recrear; `missed` → delta completo.
- **Flag `CALENDAR_WEBHOOKS_ENABLED`**, apagado en local salvo túnel.
- **Hostinger:** latencia de punta a punta de 60-70 s. Verificar que el WAF (ModSecurity) no bloquea los POST de Microsoft ni el `validationToken`, y el límite de procesos simultáneos durante la validación.

### 6.6 Cuerpo HTML (F5)

- **Saneado en el servidor** con `symfony/html-sanitizer` (dependencia nueva):
  - **etiquetas:** `p br div span b strong i em u s ul ol li blockquote pre code hr h3-h6 table thead tbody tr th td a`;
  - **atributos:** solo `a[href]` y `td/th[colspan,rowspan]`;
  - **esquemas:** `https`, `http`, `mailto`, `tel`;
  - **enlaces:** `rel="noopener noreferrer nofollow"` y `target="_blank"` forzados;
  - **imágenes:** se eliminan todas (se sustituyen por "[imagen]");
  - **siempre fuera:** `style`, `class`, `id`, comentarios condicionales de MSO, `on*`, `script`, `iframe`, `svg`.
- **Truncado:** 2000 caracteres visibles recorriendo el DOM y cerrando etiquetas, y se vuelve a sanear. "Ver completo en Outlook" solo si `webLink` empieza por `https://outlook.office.com/` o `https://outlook.office365.com/`.
- **Almacenamiento:** `description` en texto plano (es lo que se edita y se busca, y se envía como `text`); `description_html` saneado. **Nunca** se guarda el HTML crudo.
- **Vue:** componente `SafeEventBody` de solo lectura con `v-html` de `description_html`, pasado además por DOMPurify con una configuración estricta propia (no con `sanitize.ts`, N7), y estilos del proyecto que funcionan en modo oscuro. El PATCH no envía `body` si la descripción no cambió (R-D14).
- **CSP (N6, SEC-36).** Antes de reducir `img-src` hay que revisar las fuentes de avatares y de branding.

### 6.7 Colas en Hostinger (F0)

- **Cron único en Hostinger** ("Personalizado", cada minuto):
  `/usr/bin/php /home/u938253689/<ruta-de-la-app>/artisan schedule:run >> /dev/null 2>&1`
- **`routes/console.php`**, como **última** entrada:
  `Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3 --queue=high,default,calendar')->everyMinute()->withoutOverlapping(5);`
- **Jobs idempotentes:** el worker puede morir a mitad por límites de CPU.
- **Verificar en staging:** cron cada minuto, PHP CLI ≥ 8.2, `proc_open`, `pcntl`, la tabla `cache_locks` y que la tabla `jobs` se vacía.
- **Local:** alinear `QUEUE_CONNECTION=database` con `CLAUDE.md` (N12).

---

## 7. Fases, checklist y DoD

Orden: **F0 → F1 → F3a → F2 (+ lectura de F5) → F3b → F4 → F5 → F6**. Cada fase cumple el DoD de `CLAUDE.md` por su cuenta: tests de autorización y aislamiento **en la misma fase**, migraciones de permisos (G4), i18n FLAT es/en/fr, `/code-review`, `MEMORY.md`.

### F0 — Contención (M) — ✅ implementada 2026-12-01
- [x] `CalendarOAuthCredentials` (sistema + `5dcfcd60-…`); refresh de calendario sin `/common`; storage intacto (N4, M13/I3, SEC-2)
- [x] Quitar el modo aplicación, `withUser`, `provisionMicrosoftUsers` y la autoalta en `pull` (H1, H2, SEC-1)
- [x] `getConnectedProviders()` / `pull()` solo `active`; desconectar = borrar token + `paused` + `sync_detached_at` (H3, D7, SEC-14)
- [x] `CalendarReauthRequired`, `reauth_required`, lock por token (M1, M2, SEC-12, SEC-13)
- [x] `status.connected` exige token; `retry` y logs sin mensajes ni cuerpos (M10, B6, SEC-15)
- [x] Usuarios y despachos inactivos excluidos del job (D13)
- [x] `queue:work` en el scheduler (N12, R-D19)
- [x] Migración y comando `calendar:purge-unconsented` (E5), primero `--dry-run` en staging
- [x] Tests: T-U9, T-U10, T-U12, T-U15, T-J1, T-J2, T-F6, T-F7 (Spec 73 §6) + SEC-1, SEC-2, SEC-11…SEC-15
- [ ] **Acciones manuales (pendientes, fuera del código):** quitar en Entra el permiso de aplicación `Calendars.ReadWrite` y su consentimiento; `MICROSOFT_TENANT_ID=5dcfcd60-…` en staging y producción; crear el cron en Hostinger

> **Notas de implementación F0:**
> - `CalendarOAuthCredentials` (sistema + `MICROSOFT_TENANT_ID`; rechaza `common`/`organizations`/`consumers`). La renovación de calendario vive en `OAuthTokenService::refreshUserCalendarToken()`; la de storage no se tocó.
> - `getValidUserCalendarToken()` ya no devuelve `null`: lanza `CalendarReauthRequired` (motivos enumerados) o `RuntimeException` (transitorio → circuit breaker).
> - Nuevo estado `reauth_required` y `last_error_code` (la API ya no expone `last_error`). `events.sync_detached_at`.
> - `LegacyCalendarCleanup` (lo usa la migración `2026_12_01_000001` y el comando `calendar:purge-unconsented`). En dev: 3 conexiones auto-provisionadas → `paused`; 0 eventos que purgar.
> - El push sigue con `SyncEventToCalendarJob` y `$isPulling` hasta F3b. El inicio del flujo sigue siendo `GET …/redirect` con `state` en caché hasta F1 (H5).
> - Tests: `tests/Feature/Calendar/CalendarSyncContainmentTest.php` (30). `/code-review` aplicado (10 hallazgos: 9 corregidos; `sync_detached_at` por proveedor queda para F2).
> - Adelantado de F1: errores del callback como códigos enumerados (SEC-9). Sigue pendiente en F1 el resto de H5.

### F1 — Seguridad OAuth y acceso (M)
- [ ] `POST …/authorize` + callback con `web`/`auth`/sesión única, PKCE, `nonce`, `id_token` (H5, SEC-3…SEC-10)
- [ ] `account_oid/upn/tid`, unicidad de `oid`, bloqueo si la cuenta no coincide (E3, SEC-7, SEC-8)
- [ ] Migración de permisos `calendar_sync.connect` + `events.*` (N11) + `events.assign_others` para admin, consultor y apoyo (E4); rutas con `permission:`; `v-can` en el perfil
- [ ] Exclusión Google/Microsoft 409 + migración de datos D6
- [ ] Pantalla de consentimiento + `consented_at` (SEC-39)
- [ ] `SESSION_ENCRYPT` (N5, SEC-37), `previous_keys` (N16, SEC-38)
- [ ] B5, B7
- [ ] Tests T-H5-1…T-H5-10, T-F1…T-F5, T-F10

### F3a — Visibilidad y privacidad (M)
- [ ] `events.is_private` (se rellena desde `sensitivity` con el pull actual); selector en el formulario
- [ ] `EventAccess` + `EventPolicy` + excepción en `Gate::before` (N3, E1, E2); importados de Google en solo lectura (E7)
- [ ] `EventResource` redactado + `can.*`; `show`, `clone`, búsqueda, `ImportantDateAlert`, `scopeInDateRange` (N1, N2, N8, B8, SEC-23…SEC-26, SEC-30)
- [ ] Bloque "Ocupado" en `calendar.vue`; `meta.permission` en la ruta
- [ ] Tests T-F9, T-F11 + SEC-23…SEC-26, SEC-30 (rol sin permiso 403, otro despacho 404, dueño 200)

### F2 — Pull delta (L)
- [ ] Migraciones de `events` y `calendar_sync_status` (§4.1, §4.2)
- [ ] `CalendarReader`/`CalendarWriter`; `DispatchCalendarSyncJob` + `RunMicrosoftDeltaJob` troceados
- [ ] Ventana, re-base, generación, barrido, 410; `*Quietly` (H6, N13, N14, N15)
- [ ] `Prefer` de zona del perfil; todo el día canónico (N10, M6, D15)
- [ ] Callback y `pull` solo encolan (M12)
- [ ] Limpieza de los series master antiguos; Google adaptado a la interfaz
- [ ] Frontend: `@fullcalendar/luxon3` + `timeZone` del perfil; `EventFormModal` convierte desde la zona del perfil; aviso si la zona del perfil es `UTC` (R-D15)
- [ ] Saneado de `description_html` en lectura (adelanto de F5)
- [ ] Tests T-U1…T-U8, T-U14, T-U16, T-U17 (fixtures de Graph en `tests/Fixtures/graph/`)

### F3b — Push bidireccional (L)
- [ ] `ReconcileEventPushJob`; `transactionId`, `If-Match`, `pending_push_fields`, `push_status` visible en la UI (M3, M5, M7)
- [ ] Reglas de organizador y asistente; reasignación R-D18; borrado de reuniones (E6: confirmación si organizador, 403 si asistente); `accept_assigned_push` (E4)
- [ ] Payload en lista blanca + pie; controles de terceros (N9, SEC-27…SEC-29, SEC-31, SEC-32)
- [ ] Eliminar `$isPulling`; observer con `getChanges()`; manejador `restored`
- [ ] Tests T-J3, T-J4, T-J5, T-O1 + SEC-27…SEC-32

### F4 — Webhooks (M)
- [ ] `calendar_subscriptions`, endpoints, limitador, middleware de tamaño, alta, renovación, ciclo de vida, flag
- [ ] Borrado de suscripciones al desconectar, desactivar o perder el permiso (SEC-14, SEC-22)
- [ ] Tests SEC-16…SEC-22; prueba manual con túnel o staging
- [ ] **Manual:** comprobar el WAF de Hostinger

### F5 — Cuerpo HTML y CSP (S-M)
- [ ] `symfony/html-sanitizer`, truncado seguro, `webLink`, `SafeEventBody` + DOMPurify estricto, PATCH sin `body` (M9, D14)
- [ ] CSP endurecida (N6)
- [ ] Tests SEC-33…SEC-36

### F6 — Validación y cierre (M)
- [ ] Plan manual §4 de la Spec 73, reescrito para el modo delegado (sin MP-1B ni MP-9.5; con MP-9.6 rehecho como en T-H5), en staging
- [ ] Borrar `sync_token` y `synced_by_user_id`
- [ ] `CLAUDE.md`: G8 obsoleto, G18 actualizado con D6, excepción de G25 para `Event`, gotchas nuevas
- [ ] `spec/INDEX.md`: Spec 62 de `DONE` a `PART` (hasta cerrar esta spec); 73 y 76 → `DONE`

---

## 8. Tests

Los tests de la Spec 73 (§6) siguen vigentes, con estos ajustes: **T-F1 se elimina** (no hay `auto_connected`); T-F2 pasa a usar `POST /authorize`; T-F12 y T-F13 se sustituyen por T-H5-1…T-H5-10 y SEC-7. A eso se suman los tests de la columna "Verificación" de §5.

Convenciones:
- MySQL `vite_it_testing`, `RefreshDatabase`, `Http::fake()` + `Http::preventStrayRequests()`, `Bus::fake()`/`Queue::fake()`, `Log::spy()` para SEC-15;
- fixtures de Graph en `tests/Fixtures/graph/`: delta con ocurrencias, excepción, `@removed`, 410, 429 con `Retry-After`, privado, HTML malicioso, notificaciones de webhook y lifecycle;
- frontend con Vitest para `SafeEventBody`, el bloque "Ocupado" y la conversión de zona.

---

## 9. Riesgos

| Riesgo | Mitigación |
|---|---|
| Se rompe storage (OneDrive/SharePoint) al tocar `OAuthTokenService` / `OAuthCredentialService` | Clase separada `CalendarOAuthCredentials`; refresh por `purpose`; tests de regresión de storage |
| Tokens actuales inservibles tras F0 (app del despacho, `tid` ajeno o `/common`) | `reauth_required` + aviso "Reconectar"; comunicarlo a los usuarios |
| Pérdida de `case_id` en los series master antiguos | Contar antes de F2 en producción; barrido documentado; papelera 30 días |
| WAF o límites de Hostinger bloquean los webhooks | Sondeo de respaldo cada 15 min; flag para desactivar los webhooks |
| `Gate::before` modificado afecta a otros módulos | La excepción se limita a `Event`, con tests de admin en otros recursos |
| Volumen de cambios en `apps/calendar` (zona del perfil con luxon) | Fase F2 con QA manual en dos zonas distintas de UTC |
| Datos personales de terceros en eventos importados | Minimización en `normalizeEvent`, privacidad por defecto según Outlook, consentimiento explícito |

---

## 10. Acciones fuera del código

1. **Entra (app del sistema):**
   - quitar el permiso de **aplicación** `Calendars.ReadWrite` y su *admin consent*;
   - verificar los permisos delegados `openid`, `profile`, `offline_access`, `User.Read` y `Calendars.ReadWrite` (opcionalmente *admin consent* para los delegados, I4);
   - verificar la redirect URI `{APP_URL}/api/calendar-oauth/microsoft/callback` para staging y producción;
   - poner caducidad de 6-12 meses al secreto.
2. **`.env` en staging y producción:**
   - `MICROSOFT_TENANT_ID=5dcfcd60-c5f5-446f-9df2-078baa854656`;
   - `SESSION_ENCRYPT=true`;
   - `APP_DEBUG=false`;
   - `LOG_LEVEL=warning`;
   - `QUEUE_CONNECTION=database`.
3. **Hostinger:**
   - cron cada minuto (§6.7);
   - el document root apunta a `public/` (`curl /.env` → 403/404);
   - copia offline de `APP_KEY` separada de los backups.

---

## 11. Decisiones (preguntas Q1-Q7 respondidas el 2026-12-01)

| # | Pregunta | Decisión | Aplicación |
|---|---|---|---|
| E1 (Q1) | ¿Admin y super-admin ven los detalles de privados ajenos o editan el Outlook de otro? | **No** | `Gate::before` devuelve `null` para las abilities de `Event` y `EventAccess` decide también para `admin` y `super-admin`: ven los privados ajenos como "Ocupado" y no pueden editar ni borrar importados de otro buzón. Pueden crear y asignar eventos **locales** (con E4). Documentar como excepción de G25 en `CLAUDE.md` (F6). Tests: admin → redactado en `index`/`show`, 403 en `update`/`delete` de un importado ajeno, y regresión del bypass en otros recursos (F3a) |
| E2 (Q2) | Evento local privado creado por A y asignado a B: ¿quién ve los detalles y edita? | **Ambos, A y B** | `EventAccess::canSeeDetails` y `canModify` para un local privado: `created_by` o `assigned_to_id`. Si el evento ya se subió al Outlook de B, solo B (dueño del buzón) puede modificarlo en Outlook; A edita la copia local y el push usa el token de B solo si A tiene `events.assign_others` (E4). **Confirmar al implementar F3b** |
| E3 (Q3) | Cuenta Microsoft ≠ email de VITE-IT | **Bloquear** | En el callback, comparar `preferred_username` (y `email`/`upn` del `id_token`) con `users.email` sin distinguir mayúsculas. Si no coinciden: sin guardar token, `calendar_error=account_mismatch` y mensaje "Inicia sesión con tu cuenta {email}". Test T-H5-11 (F1, SEC-8) |
| E4 (Q4) | Roles que asignan eventos a otros y desactivación por el destinatario | **Recomendación:** `events.assign_others` para `admin`, `consultor` y `apoyo` (migración, G4); el destinatario puede desactivarlo | `calendar_sync_status.accept_assigned_push` (default `true`), con aviso en la pantalla de consentimiento e interruptor en el perfil. Si está desactivado, el evento queda solo en la app (`push_status=skipped_no_connection`, motivo "el destinatario no acepta eventos de terceros") |
| E5 (Q5) | Eventos importados sin consentimiento por la auto-provisión | **Borrarlos** | Migración de datos F0, en este orden: 1) contar en producción y registrar en el log de despliegue; 2) soft delete de los eventos `sync_source='outlook'` de usuarios cuyo `calendar_sync_status` de Microsoft no tiene token delegado (importados en modo aplicación), excepto los que tengan `case_id` (se informa del número para revisión manual); 3) `forceDelete` a los 30 días con la purga de la papelera ya existente. Comando idempotente `calendar:purge-unconsented --dry-run` para ejecutarlo antes en staging |
| E6 (Q6) | Borrar en la app una reunión de Outlook | **Recomendación:** organizador con asistentes → permitido con confirmación explícita; asistente → bloqueado | **Organizador:** diálogo "Se enviará una cancelación a N asistentes" y el borrado envía `DELETE` a Graph. **Asistente** (`external_is_organizer=false`): `EventAccess::canDelete = false` → 403, y la UI indica "Gestiona tu asistencia desde Outlook". Tests en F3b |
| E7 (Q7) | Edición bidireccional de eventos de Google | **Solo lectura** + deuda técnica | Los importados de Google (`external_provider='google'`): `canModify = false` en `EventAccess` (salvo los campos locales `case_id` y `category`, que no viajan a Google), sin arrastre ni edición en la UI, y aviso "Edítalo en Google Calendar". Los eventos **locales** de un usuario con Google conectado siguen subiéndose a Google como hoy. Registrado como **DT-23** en `MEMORY.md` |

Sin preguntas abiertas.
