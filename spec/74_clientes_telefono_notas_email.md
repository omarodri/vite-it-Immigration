---
tipo: spec
numero: 74
modulo: Clientes
dominio: CLNT/UX
estado: DONE
tags: [spec, clientes, bugfix, validacion, easymde, telefono]
relacionados:
  - "[[64_clientes_empresa_patrocinador_beneficiario|Spec 64]]"
  - "[[31_telefono_internacional_enrichment_companions|Spec 31]]"
---

# [[74_clientes_telefono_notas_email|Spec 74]] — Clientes: teléfono y email opcionales, normalización de email, iconos del editor de Notas y bug de email duplicado al editar

| Campo | Valor |
|---|---|
| Tipo | Bug + ajustes acotados (sin permisos ni endpoints nuevos) |
| Fecha | 2026-11-30 (decisiones del usuario incorporadas el mismo día, ver §6) |
| Alcance | `views/clients/create.vue`, `views/clients/edit.vue`, `UpdateClientRequest`, `Client` (mutators), `ClientService`, `ClientPromotionService`, `clients/show.vue`, `cases/show.vue`, `GlobalSearchService`, `markdown-editor.css`, tests `ClientTest` / `ClientPromotionTest` |
| Migración BD | **Sin cambios de esquema.** Solo 1 migración de **datos** para normalizar los emails existentes (§4) |
| Relacionado | DT-20: el rojo de `ClientTest` (1) es exactamente el bug del §1 |

---

## 1. Bug — "A client with this email already exists." al editar un cliente

### 1.1 Situación actual y causa raíz (confirmada)

**Reproducción:** el test existente `tests/Feature/ClientTest.php:422` `test_can_update_client_keeping_same_email` **falla hoy**:

```
PUT /api/clients/{id}  { first_name: 'Updated', email: 'unchanged@example.com' }
→ 422 {"errors":{"email":["A client with this email already exists."]}}   (esperado 200)
```

**Flujo trazado:**

1. `edit.vue:628` construye el payload con **todos** los campos no vacíos del formulario (no solo los modificados, pese al comentario). Por eso el `email` actual del cliente se envía siempre, aunque no se haya cambiado.
2. `clientStore.updateClient()` hace `PUT /api/clients/{id}`. El verbo y el id son correctos (`routes/api.php:113` usa `apiResource`), así que **se descarta la hipótesis de "se envía como creación"**.
3. `ClientController::update(UpdateClientRequest $request, Client $client)` (`ClientController.php:149`).
4. **Origen del fallo:** `UpdateClientRequest` (`app/Http/Requests/Client/UpdateClientRequest.php:32-35`) es un *dispatcher* de Spec 64. Obtiene las reglas instanciando un request **nuevo**:
   ```php
   $rules = (new UpdatePersonClientRequest())->setContainer(app())->rules();
   ```
   Esa instancia nueva no tiene *route resolver*. Dentro de `UpdatePersonClientRequest::rules()` (`:28`), `$this->route('client')` llama a `Request::route()`, que devuelve `null` porque `getRouteResolver()` devuelve una closure vacía (`vendor/.../Http/Request.php:665-674, 738-743`). El resultado es `$clientId = null` y `Rule::unique('clients')->...->ignore(null)` (`:56`), así que **la regla de unicidad no excluye al propio cliente**: el email del registro choca consigo mismo.
5. La capa de servicio (`ClientService::updateClient`, `:86-90`) **sí** excluye correctamente `$client->id`, pero nunca se llega a ejecutar porque falla antes la validación.

**Mismo defecto, otros campos** (mismo `ignore($clientId)` con null):
- `phone` → "A client with this phone number already exists." (`UpdatePersonClientRequest.php:68-70`, `UpdateCompanyClientRequest.php:74-76`).
- `tax_id` de empresas → "A company with this tax ID already exists." (`UpdateCompanyClientRequest.php:42-44`).

En la práctica **ningún cliente con email, teléfono o tax_id puede editarse**. Solo aparece el error del email porque `edit.vue:672-674` muestra únicamente el primero.

**Introducido por:** commit `8d44ce0` (Spec 64, dispatcher B2B). Antes, el request era único y tenía la ruta.

**Hipótesis descartadas (con evidencia):**

| Hipótesis | Resultado |
|---|---|
| Edición enviada como creación (POST / sin id) | ❌ `PUT /api/clients/{id}`, el controller recibe `Client $client` por *binding* |
| Mayúsculas / espacios | ❌ No es la causa. `TrimStrings` + `ConvertEmptyStringsToNull` están activos (`app/Http/Kernel.php:22-23`), y la columna `email` usa `utf8mb4_unicode_ci` (comparación *case-insensitive*), así que `Foo@x.com` y `foo@x.com` ya se consideran iguales. Con el fix, el `ignore(id)` cubre también el propio email escrito con otras mayúsculas |
| Clientes soft-deleted que cuentan | ❌ La regla tiene `whereNull('deleted_at')`, el servicio usa el scope `SoftDeletes` por defecto y el índice real es `(tenant_id, email, deleted_at)` |

### 1.2 Solución propuesta

En `UpdateClientRequest::rules()` y `messages()`, propagar el *route resolver* (y el *user resolver*) a la instancia hija:

```php
private function delegate(): FormRequest
{
    $client = $this->route('client');
    $child  = ($client instanceof Client && $client->type === 'company')
        ? new UpdateCompanyClientRequest()
        : new UpdatePersonClientRequest();

    return $child->setContainer(app())
        ->setRouteResolver($this->getRouteResolver())
        ->setUserResolver($this->getUserResolver());
}
```

Es un fix mínimo que no toca las reglas de unicidad (se mantienen intactas: tenant + `deleted_at IS NULL` + ignore propio). `StoreClientRequest` usa el mismo patrón, pero no le afecta porque al crear no hay `ignore`. Aun así conviene aplicar el mismo helper allí por coherencia (opcional).

**Archivos:** `app/Http/Requests/Client/UpdateClientRequest.php`.

### 1.3 Criterios de aceptación

| # | Caso | Esperado |
|---|---|---|
| E1 | Editar persona sin cambiar el email | 200 |
| E2 | Editar persona cambiando a un email nuevo libre | 200, email actualizado |
| E3 | Editar con el email de **otro** cliente del mismo tenant | 422 `errors.email` |
| E4 | Igual que E3 pero en mayúsculas o con espacios (`  OTHER@Example.com `) | 422 `errors.email` |
| E5 | Editar con su propio email en otras mayúsculas (`Unchanged@Example.com`) | 200 |
| E6 | Editar con el email de un cliente **soft-deleted** | 200 (el de la papelera no cuenta; el conflicto lo gestiona `TrashService` al restaurar) |
| E7 | Editar con el email de un cliente de **otro tenant** | 200 |
| E8 | Editar sin cambiar teléfono / tax_id (persona y empresa) | 200 |
| E9 | Editar con el teléfono o tax_id de otro cliente | 422 en el campo correspondiente |
| E10 | Desde la UI: abrir edición, cambiar solo las notas y guardar | Guardado OK, redirección al detalle |

### 1.4 Tests

- `ClientTest::test_can_update_client_keeping_same_email`: existente, debe pasar a verde (cierra 1 de los 21 rojos de DT-20).
- Nuevos en `ClientTest`: E4, E5, E6, E7, E8 (persona con teléfono y empresa con tax_id) y E9 (teléfono y tax_id).
- `test_cannot_update_client_with_duplicate_email`: existente, debe seguir en verde.

### 1.5 Riesgos

- Bajo. Solo cambia la resolución de `$clientId` en el request hijo.
- **Riesgo aceptado (decisión D5):** el índice `(tenant_id, email, deleted_at)` **no impide en BD** duplicados entre filas activas (en MySQL `NULL ≠ NULL`). La unicidad de los activos depende de la validación de la aplicación, y dos requests concurrentes podrían colarse. Se deja así y no se abre deuda técnica.

---

## 2. Teléfono y email opcionales al crear y editar

> Decisiones D1, D2 y D3: teléfono **y email** opcionales; la promoción de acompañante deja de exigir el teléfono; sin teléfono, `phone_country_code = NULL`.

### 2.1 Situación actual (revisión por capas)

| Capa | Estado | Evidencia |
|---|---|---|
| BD | ✅ Ya es nullable | `0001_01_01_000006_create_business_tables.php:41` `phone ->nullable()`. En la BD dev: `phone varchar(255) NULL`. **No hace falta migración** |
| Índice único | ✅ Compatible con NULL | `(tenant_id, phone, deleted_at)`: varios NULL no colisionan |
| Backend: validación | ✅ Ya es opcional | `Store/UpdatePerson/CompanyClientRequest`: `'phone' => ['nullable','string','max:30', unique...]` |
| Backend: middleware | ✅ `''` → `null` | `ConvertEmptyStringsToNull` (`Kernel.php:23`) |
| Backend: servicio | ✅ | `ClientService` solo comprueba duplicados si `! empty($data['phone'])` |
| **Frontend: Vuelidate** | ❌ **Obligatorio** | `create.vue:700-702`, `edit.vue:590-592` `phone: { required }` |
| **Frontend: HTML nativo** | ❌ **Obligatorio** | `<PhoneInput required>` en `create.vue:313` y `edit.vue:257` → `<input required>` (`PhoneInput.vue:21`). El `<form>` no tiene `novalidate`, así que el navegador también bloquea el envío |
| **Frontend: etiqueta** | ❌ Asterisco `*` | `create.vue:306-308`, `edit.vue:250-251` |
| **Frontend: borrar teléfono en edición** | ❌ **No se puede vaciar** | `edit.vue:628` filtra `v !== '' && v !== null`. Si el usuario borra el teléfono, el campo **no se envía** y el backend conserva el valor anterior |
| Vistas que lo muestran | ✅ Ya toleran null | `list.vue:302` (`v-if`), `show.vue:261` (`v-if`), `cases/show.vue:239` (`v-if`), búsqueda `Client::scopeSearch` (`orWhere phone like`, null-safe) |
| Promoción acompañante → cliente | ⚠️ Exige teléfono | `ClientPromotionService.php:77-78` (`checkEligibility`, `missing_phone`) y `:116` (`assertEligible`, `'phone'`). Duplicado en el frontend en `clients/show.vue:956` y `cases/show.vue:728` |
| `phone_country_code` | ⚠️ Default `+1` | La columna tiene `->default('+1')` y el formulario inicializa `'+1'`, así que un cliente sin teléfono queda con un prefijo huérfano |
| Formato de número | — | No hay validación de formato, solo `max:30`. Si se añadiera, debe ir condicionada al valor (`nullable` ya lo garantiza en backend) |

**Email (D2):**

| Capa | Estado | Evidencia |
|---|---|---|
| BD | ✅ nullable | `create_business_tables.php:34` |
| Backend: validación | ✅ `nullable` | `Store/Update*ClientRequest` |
| **Frontend: Vuelidate** | ❌ **Obligatorio** | `create.vue:696-699`, `edit.vue:586-589` `email: { required, email }` |
| **Frontend: etiqueta** | ❌ Asterisco `*` | `create.vue:290-291`, `edit.vue:235-236` |
| Promoción acompañante → cliente | ⚠️ Exige email | `ClientPromotionService.php:74-75` y `:115`, `clients/show.vue:955`, `cases/show.vue:727` |
| Búsqueda global | ⚠️ Muestra `" · active"` sin email | `GlobalSearchService.php:49` `"{$c->email} · {$c->status}"` |
| Otras vistas | ✅ | `CaseResource` expone `null`; `TrashService:87` usa el email como subtítulo (null-safe); `TrashService:281` solo comprueba conflictos `if ($client->email)` |

No se encontraron importaciones masivas ni exportaciones de clientes que asuman teléfono o email obligatorios. `CaseResource` los expone tal cual (pueden ser `null`).

### 2.2 Solución propuesta

**Frontend** (`create.vue` y `edit.vue`):
1. **Teléfono:** eliminar la regla Vuelidate `phone`, el atributo `required` de `<PhoneInput>` del teléfono principal y el `<span class="text-danger">*</span>` de su etiqueta.
2. **Email:** eliminar `required` de la regla Vuelidate y mantener solo `email` (formato). El validador `email` de Vuelidate ya da por válido el valor vacío, así que el formato solo se comprueba si se escribe algo. Quitar también el asterisco de la etiqueta.
3. **`edit.vue`: permitir vaciar campos opcionales.** Sustituir el filtro de `:628` por un payload que envíe `null` en los campos opcionales que el usuario ha vaciado. Propuesta: guardar un snapshot `original` en `loadClient()` y enviar solo los campos **modificados** (lo que el comentario de la línea 625 ya pretendía). Un campo modificado a `''` se envía como `null`. Esto además reduce el payload y el ruido del activity log. Los campos `sometimes|string` obligatorios (`first_name`, `last_name`, `company_name`, `tax_id`) nunca llegan vacíos porque los bloquea la validación del frontend.
4. **Prefijo (D3):** si `phone` queda vacío, enviar `phone_country_code: null`. Lo mismo para `secondary_phone` / `secondary_phone_country_code`. Al cargar un cliente con prefijo `NULL`, el selector puede mostrar `+1` como sugerencia visual, pero no se envía mientras no haya número.
5. Las claves i18n `clients.phone_required` y `clients.email_required` quedan sin uso. Se eliminan de es/en/fr, comprobando antes con `grep` que no se usan en otro sitio.

**Backend:**
6. **`ClientService::createClient` / `updateClient`:** regla de dominio `phone` vacío → `phone_country_code = null`, y lo mismo para el teléfono secundario. En `create`, si no llega número, se fija explícitamente `null` para que no aplique el default `'+1'` de la columna. En `update`, solo se aplica cuando el payload trae `phone` (o `secondary_phone`) a `null`. Así se cubren también los llamadores programáticos y la promoción.
7. **Promoción (D1 + coherencia con D2):** en `ClientPromotionService`, quitar `missing_phone` / `'phone'` y `missing_email` / `'email'` de `checkEligibility()` (`:74-78`) y de `assertEligible()` (`:115-116`). La comprobación de duplicados (`email_exists_in_clients`, `phone_exists_in_clients`) se mantiene, porque ya está condicionada a `! empty(...)`. Replicar el cambio en los cálculos de elegibilidad del frontend: `clients/show.vue:955-956` y `cases/show.vue:727-728`. Las claves i18n de `missing_phone` / `missing_email` solo se eliminan si no quedan referencias.
8. **`GlobalSearchService.php:49`:** construir `description` sin el separador cuando no hay email (p. ej., `implode(' · ', array_filter([$c->email, $c->status]))`).

**Archivos:** `create.vue`, `edit.vue`, `clients/show.vue`, `cases/show.vue`, `ClientService.php`, `ClientPromotionService.php`, `GlobalSearchService.php`, `locales/{es,en,fr}.json`.

### 2.3 Criterios de aceptación

| # | Caso | Esperado |
|---|---|---|
| T1 | Crear persona sin teléfono | 201, `phone = NULL` en BD (no `''`) |
| T2 | Crear empresa sin teléfono | 201, `phone = NULL` |
| T3 | Crear con teléfono | 201, teléfono guardado |
| T4 | Crear dos clientes sin teléfono en el mismo tenant | Ambos 201 (sin choque de unicidad) |
| T5 | Editar un cliente sin teléfono sin añadirlo | 200, sigue `NULL` |
| T6 | Editar añadiendo teléfono | 200, guardado |
| T7 | Editar **borrando** un teléfono existente | 200, `phone = NULL` en BD |
| T8 | Crear o editar con el teléfono de otro cliente | 422 `errors.phone` (unicidad intacta) |
| T9 | UI: el campo teléfono no muestra `*` y el navegador no bloquea el envío vacío | — |
| T10 | Detalle, listado, búsqueda y detalle de caso con cliente sin teléfono | Sin errores; celda vacía o sin enlace `tel:` |
| T11 | Crear sin teléfono | `phone_country_code = NULL` (no `+1`) |
| T12 | Editar borrando el teléfono | `phone` **y** `phone_country_code` = `NULL` |
| T13 | Ídem con el teléfono secundario | `secondary_phone_country_code = NULL` |
| M1 | Crear persona y empresa sin email | 201, `email = NULL` |
| M2 | Crear dos clientes sin email en el mismo tenant | Ambos 201 |
| M3 | Editar borrando un email existente | 200, `email = NULL` |
| M4 | Email con formato inválido (`abc@`) | Error de formato en el frontend y 422 en el backend |
| M5 | UI: el email no muestra `*` y se puede guardar vacío | — |
| M6 | Búsqueda global de un cliente sin email | Descripción `active`, sin `" · "` colgante |
| PR1 | Promover un acompañante sin teléfono (con nombre, apellido, email y mayor de edad) | Elegible; cliente creado con `phone = NULL` y `phone_country_code = NULL` |
| PR2 | Promover un acompañante sin email | Elegible; cliente creado con `email = NULL` |
| PR3 | Promover un acompañante cuyo teléfono o email ya existe en clientes | Sigue bloqueado (`*_exists_in_clients`) |
| PR4 | UI: botón "Promover" habilitado en `clients/show` y `cases/show` para PR1 y PR2 | — |

### 2.4 Tests

- `ClientTest`: T1, T2, T4, T7, T11, T12 (vía API, `assertDatabaseHas([... => null])`), T8 (crear y editar), M1, M2 y M3.
- `ClientPromotionTest` (o el test de promoción existente): PR1, PR2, PR3. Hay que actualizar los tests que hoy esperan `missing_phone` / `missing_email`.
- Manual (UI): T9, T10, M5, M6, PR4 y el flujo de borrado T7 / M3 desde `edit.vue`.

### 2.5 Riesgos

- **Cambio de payload en `edit.vue` (solo campos modificados):** riesgo medio. Hay que verificar los campos derivados (`canada_status_other → other_status_1`, documentos legales, `description` desde EasyMDE) y que vaciar campos como `date_of_birth` o `email` envíe `null` sin romper la validación (`nullable` en todos ellos).
- Clientes sin teléfono ni email no podrán recibir futuras funcionalidades por SMS, WhatsApp o email (no existen hoy). El futuro portal de clientes (Spec 72) necesitará un email para invitar al cliente, y esa validación deberá hacerse en el momento de invitar, no al crear el cliente.
- El cambio de elegibilidad de promoción se duplica en backend y frontend (2 vistas). Si se olvida una, el botón quedaría deshabilitado aunque el backend acepte la promoción.

---

## 3. Iconos de la barra de herramientas del editor de Notas

> Decisión D4: glifos de texto con CSS, sin instalar Font Awesome.

### 3.1 Situación actual y causa raíz

- **Librería:** `easymde@2.20.0` (`package.json:28`), instanciada directamente en `create.vue:816` y `edit.vue:692` con `toolbar: ['bold','italic','strikethrough','|','heading-3','|','quote','|','unordered-list','ordered-list','|','horizontal-rule']`. Además, `vue3-easymde@^1.0.0` se registra globalmente en `main.ts:46-48` y solo se usa en la página demo `views/forms/markdown-editor.vue` (ruta `/forms/markdown-editor`).
- **Cómo pinta iconos EasyMDE 2.x:** usa clases de **Font Awesome** (`iconClassMap`, `node_modules/easymde/src/js/easymde.js:1461+`). Si FA no está cargado, inyecta `<link href="https://maxcdn.bootstrapcdn.com/font-awesome/latest/...">` (`:1743-1762`, opción `autoDownloadFontAwesome`).

**Causa raíz: dos defectos que se combinan**

1. **La CSP bloquea Font Awesome**, en todos los entornos. `SecurityHeaders.php:48-49` solo permite `style-src 'self' 'unsafe-inline' fonts.googleapis.com` y `font-src 'self' data: fonts.gstatic.com`. El `<link>` a `maxcdn.bootstrapcdn.com` se rechaza (error de CSP en consola) y el proyecto no tiene FA instalado como dependencia. Los `<i class="fa fa-bold">` quedan vacíos.
2. **El CSS de respaldo del proyecto no coincide con el DOM de EasyMDE 2.x.** `resources/js/src/assets/css/markdown-editor.css` (importado desde `tailwind.css:29`) ya intentó prescindir de FA sustituyendo los iconos por texto con `::before`, pero sus selectores asumen el DOM de SimpleMDE / EasyMDE 1.x (`<button class="fa fa-bold">`, ver comentario en `:4` y selectores en `:74-95`: `button.fa-bold::before`). En 2.x el DOM es:
   ```html
   <button class="bold" type="button"><i class="fa fa-bold"></i></button>
   ```
   (`easymde.js:198` pone `el.className = options.name`; `:244-260` separa las clases `fa*` en un `<i>` hijo). Ningún selector `button.fa-*` coincide, así que los botones quedan **vacíos**. La única excepción es `heading-3`: su clase `header-3` no es `fa-*` y queda en el `<button>`, por eso `button.header-3::before` sí pinta "H³".

**Alcance:** afecta a todos los usos de EasyMDE: crear cliente, editar cliente y la página demo `/forms/markdown-editor` (esta usa todo el toolbar por defecto: preview, side-by-side, fullscreen, guide…). Ocurre igual en `npm run dev` y en build, porque la CSP se aplica en todos los entornos (`SecurityHeaders.php:42-57`).

### 3.2 Solución propuesta (mínima y coherente con la decisión existente de "sin Font Awesome")

1. **`markdown-editor.css`:** reescribir los selectores de iconos para el DOM 2.x, apuntando al `<i>`:
   ```css
   .markdown-editor .editor-toolbar button i.fa-bold::before { content: 'B'; font-weight: 700; }
   /* … mismo patrón para italic, strikethrough, quote-left, list-ul, list-ol, minus, code, link, image, eye, columns, arrows-alt, question-circle, undo, redo, eraser … */
   .markdown-editor .editor-toolbar button.header-3 i::before { content: 'H\B3'; … }
   ```
   Eliminar las reglas `button.header-N::before` para no duplicar ("H³" + "H"). Ajustar el reset de fuente para incluir `button i` y `button i::before` (`font-family`, `font-style: normal`). Actualizar el comentario de cabecera (`:4`).
2. **`autoDownloadFontAwesome: false`** en ambas instancias (`create.vue:816`, `edit.vue:692`). Así se evita la petición bloqueada (error de CSP en consola y fuga de la IP del usuario a un CDN de terceros).
3. Recomendado: extraer la configuración común a `composables/useClientNotesEditor.ts` (o una constante compartida) para no duplicarla. Es opcional y lo propongo como mejora pequeña.
4. Página demo `/forms/markdown-editor`: queda arreglada con el mismo CSS, porque está dentro de `.markdown-editor`. Pasarle `autoDownloadFontAwesome: false` en `:configs`.

**Alternativa descartada (D4):** instalar `font-awesome@4.7` o `@fortawesome/fontawesome-free` por npm. Sería más fiel visualmente, pero añade una fuente de iconos completa (~75–150 KB) a un proyecto que usa iconos SVG propios (`components/icon/*`) y contradice la decisión documentada en `markdown-editor.css`.

**Archivos:** `resources/js/src/assets/css/markdown-editor.css`, `resources/js/src/views/clients/create.vue`, `resources/js/src/views/clients/edit.vue`, `resources/js/src/views/forms/markdown-editor.vue`.

### 3.3 Criterios de aceptación

| # | Caso | Esperado |
|---|---|---|
| I1 | `npm run dev`: crear cliente, toolbar de Notas | Los 8 botones muestran glifo (B, I, S̶, H³, “, ≡, 1., —) |
| I2 | Igual en editar cliente | Ídem |
| I3 | `npm run build` + servir build: crear y editar cliente | Ídem (sin depender del dev server) |
| I4 | Consola del navegador al abrir el editor | Sin errores de CSP por `maxcdn.bootstrapcdn.com` |
| I5 | Pestaña Network | Ninguna petición a `bootstrapcdn` |
| I6 | El botón "heading-3" | Un único "H³", sin duplicar |
| I7 | Hover / activo / tema oscuro | Estados visibles; contraste correcto en `dark:` |
| I8 | RTL (árabe) | Toolbar legible |
| I9 | `/forms/markdown-editor` (toolbar completo) | Todos los botones con glifo |
| I10 | Funcionalidad | Cada botón sigue aplicando su formato |

### 3.4 Tests

- Sin test automatizado de frontend en el proyecto para este componente: verificación manual I1–I10 + `npm run build` sin errores.

### 3.5 Riesgos

- Una futura actualización de EasyMDE que cambie el DOM rompería de nuevo los selectores. Mitigación: fijar la versión exacta en `package.json` (`"easymde": "2.20.0"`, hoy `^2.20.0`) y dejar en `markdown-editor.css` un comentario con el DOM esperado.
- `tailwind.css` también importa `easymde.min.css` vía `main.ts`. El CSS propio debe mantener especificidad suficiente (ya usa `.markdown-editor .editor-toolbar …`).

---

## 4. Normalización del email de clientes

> Decisión D6: normalizar.

### 4.1 Situación actual

El email se guarda tal como se escribe (`Juan.Perez@Gmail.com`). `TrimStrings` ya quita los espacios en las peticiones HTTP, pero no en los llamadores programáticos (promoción, tests, futuros importadores). La unicidad no se ve afectada porque la collation `utf8mb4_unicode_ci` no distingue mayúsculas, pero los datos quedan inconsistentes.

### 4.2 Solución propuesta

1. **Mutator en `Client`** (`app/Models/Client.php`): normaliza en un único punto, cubriendo API, promoción y cualquier llamador.
   ```php
   protected function email(): Attribute
   {
       return Attribute::make(
           set: fn (?string $value) => ($v = trim((string) $value)) === '' ? null : mb_strtolower($v),
       );
   }
   ```
   Así, además, `''` → `null` también fuera de HTTP.
2. **`prepareForValidation()`** en `StoreClientRequest` y `UpdateClientRequest` (los dispatchers): aplicar la misma normalización a `email` antes de validar, para que la regla `unique` y el mensaje de error trabajen con el valor final.
3. **`ClientService::updateClient:86`:** la comparación `$data['email'] !== $client->email` pasa a comparar valores normalizados, para no hacer una consulta de duplicados innecesaria cuando solo cambian las mayúsculas.
4. **Migración de datos** `2026_11_30_xxxxxx_normalize_client_emails.php`: `UPDATE clients SET email = NULLIF(LOWER(TRIM(email)), '') WHERE email IS NOT NULL`. Incluye filas soft-deleted (no se filtra `deleted_at`).
   - **Sin riesgo de colisión nueva:** el índice único compara con collation *case-insensitive*, así que dos valores que solo difieren en mayúsculas o espacios finales (PAD SPACE) ya eran iguales para el índice. `NULLIF` convierte un `''` heredado en `NULL`.
   - `down()`: no-op (la normalización no es reversible, y es inocua).
5. **Fuera de alcance:** emails de `companions` y `users`. Se pueden normalizar en otra spec si hace falta. Ojo: al promover un acompañante, su email llega normalizado al cliente gracias al mutator.

### 4.3 Criterios de aceptación

| # | Caso | Esperado |
|---|---|---|
| N1 | Crear con `  Juan.Perez@Gmail.COM ` | BD: `juan.perez@gmail.com` |
| N2 | Editar cambiando solo las mayúsculas del propio email | 200, guardado en minúsculas |
| N3 | Crear o editar con `OTRO@x.com` existiendo `otro@x.com` | 422 `errors.email` |
| N4 | Crear con email `''` | `email = NULL` |
| N5 | Promover un acompañante con `Ana@X.com` | Cliente con `ana@x.com` |
| N6 | Migración sobre datos con mayúsculas y espacios (incluidos soft-deleted) | Todos en minúsculas y sin espacios; sin errores de índice |
| N7 | Respuesta API (`ClientController::update`) | Devuelve el email normalizado |

### 4.4 Tests

- `ClientTest`: N1, N2, N3 (crear y editar), N4 (vía modelo: `Client::factory()->create(['email' => ''])`), N7.
- Promoción: N5.
- Migración: verificación manual sobre una copia de la BD dev (`SELECT email FROM clients WHERE email <> LOWER(TRIM(email))` → 0 filas tras migrar).

### 4.5 Riesgos

- Las búsquedas por email no cambian (la collation ya ignora mayúsculas).
- Si algún sistema externo (sync, backup restore) compara emails con sensibilidad a mayúsculas, vería el cambio. No se ha encontrado ninguno en `app/`.

---

## 5. Orden de implementación

1. **Bug email/teléfono/tax_id (§1):** fix en `UpdateClientRequest` + tests. Es bloqueante, porque hoy no se puede editar ningún cliente, y cierra 1 rojo de DT-20.
2. **Normalización del email (§4):** mutator + `prepareForValidation` + migración de datos + tests. Va junto al §1 porque toca los mismos requests y tests de email.
3. **Teléfono y email opcionales + promoción (§2):** frontend, payload de `edit.vue`, `ClientService` (prefijos), `ClientPromotionService`, vistas de elegibilidad y `GlobalSearchService`. Va después del §1 porque T7, T8 y M3 necesitan que la edición funcione.
4. **Iconos del editor (§3):** CSS + `autoDownloadFontAwesome: false` + versión exacta de EasyMDE. Es independiente y de bajo riesgo.

Un commit por fase (`Fix: …`). DoD: `./vendor/bin/phpunit` (sin nuevos rojos respecto a DT-20) + `npm run build` + `/code-review` + `MEMORY.md`.

---

## 6. Decisiones (2026-11-30)

| # | Pregunta | Decisión |
|---|---|---|
| D1 | ¿La promoción de acompañante sigue exigiendo teléfono? | **No**, deja de exigirlo |
| D2 | ¿Email obligatorio en el formulario? | **No**, opcional. Por coherencia con D1, la promoción tampoco exige email (§2.2 punto 7) |
| D3 | `phone_country_code` sin teléfono | **`NULL`** (aplica también al teléfono secundario) |
| D4 | Iconos del editor | **Glifos de texto con CSS**, sin Font Awesome |
| D5 | Unicidad de email/teléfono en BD frente a concurrencia | **Se deja así** (validación en la aplicación), sin deuda técnica |
| D6 | Normalizar emails | **Sí**: minúsculas + trim, con mutator + migración de datos (§4) |

Sin preguntas abiertas.
