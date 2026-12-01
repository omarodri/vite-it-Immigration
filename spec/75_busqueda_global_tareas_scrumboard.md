---
tipo: spec
numero: 75
modulo: Búsqueda Global / Scrumboard
dominio: WFLOW/UX
estado: DONE
tags: [spec, busqueda-global, scrumboard, permisos, ux]
relacionados:
  - "[[18_scrum_board_kanban|Spec 18]]"
  - "[[71_scrumboard_vista_lista|Spec 71]]"
---

# [[75_busqueda_global_tareas_scrumboard|Spec 75]] — Búsqueda global: tareas del Scrumboard

| Campo | Valor |
|---|---|
| Tipo | Feature mediano (API + frontend). Sin migraciones ni seeders |
| Fecha | 2026-11-30 (decisiones del usuario incorporadas el mismo día, ver §8) |
| Alcance | `GlobalSearchService`, `GlobalSearch.vue`, `ScrumBoard.vue`, tipos e i18n de búsqueda |
| Fuera de alcance | DT-17 (autorización de la API / ruta del tablero), migración de permisos `scrum.*`, escape de comodines, agrupación con cabeceras |

---

## 1. Funcionamiento actual

### 1.1 Componente (barra superior)

`resources/js/src/components/layout/GlobalSearch.vue`, montado en `components/layout/Header.vue:63`.

- **Apertura:** es un `<input>` fijo en el header, no un modal. `Ctrl+K` / `Cmd+K` (listener global en `window`, `:155-161`) lo enfoca y pone `isOpen = true`.
- **Disparo:** `watch(query)` (`:107-127`):
  - con menos de 2 caracteres, vacía la lista y cierra el desplegable;
  - con 2 o más, pone `isLoading` y llama a la API con un **debounce de 300 ms**.
- **Presentación:** es una **lista plana**, no hay grupos con cabecera. `searchService.search()` (`services/searchService.ts:6-14`) aplana `results` con `Object.values(...).flat()`, así que el orden visual es el de las claves que devuelve el backend. Cada fila lleva una **insignia de tipo** (`search.types.<type>`, colores en `badgeClasses` `:95-102`), un `label` y una `description` de una línea. La altura máxima es de 320 px, con scroll.
- **Teclado:** ↑/↓ (`navigateDown/Up`), Enter (`selectActive`), Esc (`close`). El hover sincroniza `activeIndex`. Hay atributos ARIA `combobox` / `listbox` / `option`. Hacer clic fuera cierra.
- **Selección:** `router.push(item.route)` y después `close()`, que **vacía la consulta**.
- **Estados:**
  - carga: spinner + `search.loading`;
  - vacío: `search.no_results`;
  - **error:** cae en `catch {}` → `results = []` → se muestra "Sin resultados". **No hay estado de error propio.**
- **Carreras:** no se cancelan las peticiones en curso ni se descartan respuestas antiguas. Una respuesta lenta de una consulta anterior puede pisar la de la consulta actual.

### 1.2 Backend

- **Ruta:** `GET /api/search` (`routes/api.php:81`), dentro del grupo `auth:sanctum + tenant + ensure.single.session`, con `throttle:60,1`.
- **Controlador:** `app/Http/Controllers/Api/GlobalSearchController.php`.
  - Valida `q` (`required|string|min:2|max:100`) y `limit` (`1..10`, por defecto 5).
  - Responde `{ query, results: { <grupo>: SearchResultDTO[] }, totals: { <grupo>: int } }`.
- **Servicio:** `app/Services/Search/GlobalSearchService.php`. Es un único método `search()`, sin patrón de proveedores. Cada entidad es un bloque copiado con la misma estructura:
  1. Gate `$user->can('<recurso>.view')`.
  2. `Cache::remember("search.{tenant}.{md5(q)}.<grupo>", 30 s, …)`.
  3. `Model::where('tenant_id')->where(LIKE '%q%' sobre 1-3 columnas)->limit($limit)->get([...])`.
  4. Mapeo a `SearchResultDTO` (`app/DTOs/SearchResultDTO.php`: `id, type, label, description, route`).
- **Motor de búsqueda:** no hay índice ni motor de búsqueda (ni FULLTEXT, Scout, Meilisearch o Elasticsearch). Todo son `LIKE '%q%'`, que hacen un scan acotado por `tenant_id`. La collation `utf8mb4_unicode_ci` hace que la búsqueda **ignore mayúsculas y acentos** (`tramite` encuentra `Trámite`).
- **Comodines:** **no se escapan.** `%` y `_` dentro de `q` actúan como comodines de LIKE. Es un defecto de todos los grupos actuales.
- **`totals`:** es `count()` del resultado **ya limitado**, no el total real. El frontend no lo usa.

### 1.3 Grupos actuales (en orden de respuesta)

| Clave | `type` | Permiso | Columnas buscadas | `route` |
|---|---|---|---|---|
| `clients` | client | `clients.view` | display_name, email, tax_id | `/clients/{id}` |
| `cases` | case | `cases.view` | case_number, description | `/cases/{id}` |
| `companions` | companion | `companions.view` | first_name, last_name | `/clients/{client_id}` |
| `events` | event | — (siempre) | title, description | `/apps/calendar` |
| `todos` | todo | — (solo los asignados al usuario) | title, description | `/apps/todolist` |
| `trash` | trash | `trash.view` | clientes, casos y acompañantes en papelera | `/trash` |

Hay 7 a 9 consultas por búsqueda, secuenciales y cada una cacheada 30 s. **No existen tests** de `/api/search`.

### 1.4 Scrumboard

- **Tablero único por tenant:** `scrum_columns` (`tenant_id, title, order_index`) y `scrum_tasks` (`database/migrations/0001_01_01_000007_create_app_feature_tables.php:31-63`). Ambos modelos usan `BelongsToTenant`.
- **Modelo `app/Models/ScrumTask.php`:**
  - campos: `title` (255), `description` (TEXT), `tags` (JSON, **collation binaria**), `category`, `due_date`, `assigned_to_id` → `users`, `case_id` → `cases` (el expediente, cuyo `case_number` aparece como `#…` en tarjetas y filas), `is_completed`, `order_index`;
  - la columna sale de `scrum_column_id`;
  - **no tiene un código o id visible propio** (en la UI no se muestra `task.id`);
  - **no tiene `SoftDeletes` ni estado "archivada".** "Finalizada" es `is_completed = true`. El tablero oculta las finalizadas por defecto (`store.showCompleted`, Spec 71) y borrar elimina la fila definitivamente;
  - índices: `(tenant_id, assigned_to_id)`, `(scrum_column_id, order_index)`, `case_id`, `due_date`. **Ninguno sobre `title`.**
- **Volumen en dev:** 6 tareas y 4 columnas.
- **Popup de detalle:** `views/apps/scrumboard/components/ScrumTaskModal.vue`, montado por `ScrumBoard.vue:45` con `:is-open="showTaskModal" :task="editingTask"`.
  - Se abre con `openEditTask(task)` (`ScrumBoard.vue:144-148`).
  - Al abrirse, el modal pide el detalle completo con `scrumService.getTask(id)` (`ScrumTaskModal.vue:256-262`), así que **le basta un objeto con `id` y `scrum_column_id`**.
  - `store.findTask(id)` (`stores/scrum.ts:107-113`) busca la tarea en el tablero cargado.
  - El popup es el **formulario de edición** (no hay vista de solo lectura).
- **Enlace directo:** **no existe.** `/apps/scrumboard` (`router/index.ts:90-93`) no lee ningún query param y no tiene `meta.permission`.
- **Permisos:**
  - En la BD existen `scrum.view/create/edit/delete`. `scrum.view` lo tienen `super-admin`, `admin`, `consultor` y `apoyo`; **no** lo tienen `contador`, `cliente` ni `user`.
  - **Solo se crean en `RolePermissionSeeder`** (`:100-103`), no en una migración → viola G4: un entorno migrado sin seeders no tiene `scrum.view`.
  - `Sidebar.vue:983` define `canViewScrumboard` con `'scrumboard.view'`, un permiso **que no existe**. Además, ese computed no se usa: el enlace del sidebar no tiene `v-if`.
  - **DT-17:** ningún endpoint `/api/scrum/*` llama a `authorize()`. Cualquier usuario autenticado del tenant puede leer el tablero por API.

---

## 2. Requisitos

| # | Requisito |
|---|---|
| R1 | La búsqueda global devuelve tareas del scrumboard en un grupo propio (`scrum_tasks`, `type: 'scrum_task'`), con insignia propia y el mismo estilo que el resto. |
| R2 | Coincide por **título** de la tarea (`LIKE '%q%'`). |
| R3 | Coincide por **código de expediente** vinculado (`cases.case_number LIKE '%q%'`), ignorando un `#` inicial en la consulta (`#VIT-0012` = `VIT-0012`), porque así se muestra en tarjetas y filas. No coincide con expedientes en papelera. |
| R4 | Descripción y etiquetas **no** se buscan en esta versión (ver §3.4 y D3). |
| R5 | Cada resultado muestra `label` = título y `description` = `columna · asignado · #expediente`, omitiendo las partes vacías. Si la tarea está finalizada, el frontend añade `· Finalizada` traducido (ver §3.1.4). La insignia dice **"Tarea de tablero"** (D6). |
| R6 | Solo ven tareas los usuarios con `scrum.view` (o admin/super-admin por `Gate::before`). Se controla en el **backend**: sin permiso, la clave `scrum_tasks` **no aparece** en la respuesta. |
| R7 | Aislamiento multi-tenant: nunca se devuelven tareas de otro tenant. |
| R8 | Al seleccionar un resultado se navega a `/apps/scrumboard?task={id}` y se abre el `ScrumTaskModal` existente con esa tarea. |
| R9 | Funciona igual si el usuario **ya está** en el scrumboard (cambia solo el query, sin remontar el componente) y si viene de otra página. |
| R10 | Enlace directo: abrir `/apps/scrumboard?task={id}` en una pestaña nueva abre el popup cuando el tablero termina de cargar. Si la tarea no existe o no es del tenant, se muestra un aviso y se limpia el query. |
| R11 | Al cerrar el popup se elimina `task` del query con `router.replace`, para que refrescar la página o volver atrás no lo reabra. |
| R12 | Se incluyen las tareas finalizadas (D2). Se ordenan primero las no finalizadas y después por `updated_at desc`. |
| R13 | Mismo límite que el resto de grupos (`limit`, por defecto 5) y la misma caché de 30 s. |
| R14 | El grupo sigue exactamente el patrón de los existentes (D5/D7): misma estructura de bloque, mismo `LIKE '%q%'` **sin escape de comodines**, misma lista plana con insignia. No se modifica el funcionamiento ni la estructura de los grupos actuales. |
| R15 | Sin regresión: los grupos actuales devuelven lo mismo y la búsqueda hace como máximo **1 consulta SQL más** (sin N+1). |
| R16 | El grupo de tareas de tablero va **justo después de `todos`** y antes de `trash` (D4). |
| R17 | `GlobalSearch.vue` descarta las respuestas obsoletas: solo se muestra la respuesta de la última consulta enviada (D8). |

---

## 3. Diseño técnico

### 3.1 Backend

1. **Nuevo bloque en `GlobalSearchService::search()`**, entre `todos` y `trash` (D4). Por coherencia con el código actual va como bloque, no como refactor a proveedores (D7):
   ```php
   if ($user->can('scrum.view')) {
       $term = ltrim($query, '#');   // R3 — sin escape de comodines, igual que el resto (D5)
       $tasks = Cache::remember("{$cachePrefix}.scrum_tasks", 30, fn () =>
           ScrumTask::query()
               ->where('scrum_tasks.tenant_id', $tenantId)
               ->leftJoin('cases', function ($j) {
                   $j->on('cases.id', '=', 'scrum_tasks.case_id')->whereNull('cases.deleted_at');
               })                                            // G11: tabla `cases`
               ->join('scrum_columns', 'scrum_columns.id', '=', 'scrum_tasks.scrum_column_id')
               ->leftJoin('users', 'users.id', '=', 'scrum_tasks.assigned_to_id')
               ->where(fn ($q) => $q->where('scrum_tasks.title', 'LIKE', "%{$term}%")
                                    ->orWhere('cases.case_number', 'LIKE', "%{$term}%"))
               ->orderBy('scrum_tasks.is_completed')
               ->orderByDesc('scrum_tasks.updated_at')
               ->limit($limit)
               ->get([
                   'scrum_tasks.id', 'scrum_tasks.title', 'scrum_tasks.is_completed',
                   'scrum_columns.title as column_title', 'users.name as assignee_name',
                   'cases.case_number',
               ])
       );
       // → SearchResultDTO(type: 'scrum_task', label: title,
       //    description: implode(' · ', array_filter([column_title, assignee_name, case_number ? "#{$case_number}" : null, is_completed ? 'Finalizada' : null])),
       //    route: "/apps/scrumboard?task={$id}")
   }
   ```
   - Es **una sola consulta** con JOINs, sin N+1 (R15). El nombre del asignado es `users.name`, igual que en `ScrumTaskResource.php:26`.
   - Se filtra `tenant_id` de forma explícita y además actúa `BelongsToTenant`. Con JOINs hay que calificar las columnas (`scrum_tasks.tenant_id`) para evitar ambigüedades.
2. *(Retirado por D5: no hay helper de escape.)*
3. **Caché:** la clave usa el término normalizado. No depende del usuario: todos los que tienen `scrum.view` en el tenant ven el mismo tablero.
4. **"Finalizada":** el backend devuelve un campo extra opcional `meta.completed: bool` (solo en `scrum_task`; los demás tipos no cambian) y el frontend añade la etiqueta traducida. Para no modificar `SearchResultDTO` (D5/D7), el bloque añade `meta` al array tras `toArray()`.
5. *(Retirado por D10: no se crea migración ni seeder de permisos.)* La búsqueda usa `scrum.view` tal como existe hoy (ver §6).

### 3.2 Frontend

1. **Tipos** (`types/search.ts`): añadir `'scrum_task'` a `SearchResult['type']` y el campo opcional `meta?: { completed?: boolean }`.
2. **`GlobalSearch.vue`:**
   - `badgeClasses.scrum_task` con un color libre (p. ej. `bg-dark/10 text-dark dark:bg-white/10 dark:text-white-dark`), distinto de `todo`;
   - si `item.meta?.completed`, añadir `· {{ $t('search.completed') }}` a la descripción.

   No cambia la navegación: `router.push('/apps/scrumboard?task=12')` ya funciona.
3. **i18n (FLAT, es/en/fr + los demás locales que tengan `search.types.*`):**
   - `search.types.scrum_task`: es **"Tarea de tablero"**, en "Board task", fr "Tâche du tableau" (D6; "Tarea" sigue siendo el Todo);
   - `search.completed`: "Finalizada" / "Completed" / "Terminée";
   - `scrum_task_not_found`: "La tarea no existe o fue eliminada".
4. **`ScrumBoard.vue`: abrir la tarea desde el query** (R8-R11):
   ```ts
   const route = useRoute(); const router = useRouter();
   async function openTaskFromQuery(raw: unknown) {
       const id = Number(raw);
       if (!Number.isInteger(id) || id <= 0) return;
       await boardReady;                                   // promesa de la primera carga
       const task = store.findTask(id)
           ?? (await scrumService.getTask(id).then(r => r.data).catch(() => null));
       if (!task) { notify(t('scrum_task_not_found')); clearTaskQuery(); return; }
       openEditTask(task);
   }
   watch(() => route.query.task, openTaskFromQuery, { immediate: true });
   ```
   - `boardReady`: guardar en una variable la promesa de `store.fetchBoard()` que se lanza en `onMounted` (o exponer un `ensureLoaded()` en el store).
   - El fallback `getTask` cubre una tarea creada por otro usuario después de cargar el tablero.
   - `clearTaskQuery()`: `router.replace({ query: { ...route.query, task: undefined } })`. Se llama desde `@close` del modal y en el caso de error.
   - **No** se modifican los filtros del tablero (asignado "@me", finalizadas ocultas). El popup se abre aunque la tarjeta esté oculta por un filtro.
   - Si el usuario vuelve a seleccionar la misma tarea con el popup ya cerrado, el query se limpió en el cierre, así que el `watch` vuelve a dispararse.
5. **Sin cambios** en `ScrumTaskModal.vue`: se reutiliza tal cual.
6. **Respuestas obsoletas en `GlobalSearch.vue` (D8, R17):** contador de petición dentro del `watch(query)`:
   ```ts
   let requestSeq = 0;
   // en el setTimeout:
   const seq = ++requestSeq;
   try {
       const response = await searchService.search(val);
       if (seq !== requestSeq) return;              // llegó tarde: se descarta
       results.value = response.results;
   } catch {
       if (seq !== requestSeq) return;
       results.value = [];
   } finally {
       if (seq === requestSeq) isLoading.value = false;
   }
   ```
   Además, `close()` y el caso de menos de 2 caracteres hacen `requestSeq++` para invalidar la petición en vuelo. No cambia ningún otro comportamiento (debounce, mínimo de 2 caracteres, estados, navegación).

### 3.3 Base de datos

- **Sin migraciones de esquema ni de datos** (D10). Con el volumen esperado (cientos o pocos miles de tareas por tenant), `LIKE '%q%'` sobre `title` + JOIN por PK es despreciable frente a las 7-9 consultas actuales. Un índice B-tree sobre `title` no sirve para `%q%`.
- Si en el futuro el volumen lo exige, se pasaría a FULLTEXT (`title`) con `MATCH … AGAINST` en modo booleano, sin cambiar el contrato de la API.

### 3.4 Coste de buscar también en descripción y etiquetas (R4)

| Campo | Coste | Riesgo |
|---|---|---|
| `description` (TEXT, hasta 5000) | Scan de un TEXT por fila: unas 10-50 veces más bytes leídos que `title`. Sin índice útil. | **Ruido**: palabras comunes ("cliente", "enviar") llenarían el límite de 5 con coincidencias poco relevantes y desplazarían las de título. Habría que ordenar por relevancia (título > expediente > descripción) con un `CASE` en `ORDER BY`. |
| `tags` (JSON) | La collation es **binaria**: `LIKE` distingue mayúsculas y acentos, al revés que el resto de la búsqueda. Habría que hacer `CAST(tags AS CHAR) COLLATE utf8mb4_unicode_ci`, que también coincidiría con `[`, `"` y `,` del JSON, o usar `JSON_SEARCH` (no ignora mayúsculas). | Resultados incoherentes con el resto de grupos y sin índice posible (salvo una columna generada). |

Recomendación: v1 solo con título + expediente. Añadir descripción después con ordenación por relevancia si los usuarios lo piden (decidido: v1 sin descripción, D3).

---

## 4. Criterios de aceptación

| # | Caso | Esperado |
|---|---|---|
| CA1 | Usuario `consultor` busca "renov" y existe la tarea "Renovar permiso de trabajo" | Grupo `scrum_tasks` con esa tarea; insignia "Tarea de tablero" |
| CA2 | Búsqueda por expediente: tarea vinculada a `VIT-2026-0012`, consulta `0012` | Aparece la tarea (y el expediente en su grupo) |
| CA3 | Igual con `#VIT-2026-0012` | Aparece la tarea |
| CA4 | Mayúsculas y acentos: tarea "Trámite IRCC", consulta `tramite irc` | Aparece |
| CA5 | Caracteres especiales: consulta `50%` | Mismo comportamiento que los grupos existentes (`%` actúa como comodín, D5); sin errores ni 500 |
| CA6 | Consulta con comillas, `<`, emoji o `ñ` (`"año"`) | Sin errores; `ñ` coincide por collation |
| CA7 | Usuario `contador` o `cliente` (sin `scrum.view`) | La respuesta **no contiene** la clave `scrum_tasks` (verificado por API, no solo en la UI) |
| CA8 | Admin sin `scrum.view` explícito | Ve tareas (bypass `Gate::before`) |
| CA9 | Tarea de **otro tenant** con título coincidente | No aparece |
| CA10 | Tarea **finalizada** | Aparece después de las abiertas, con "· Finalizada" |
| CA11 | Tarea **eliminada** | No aparece (borrado definitivo). Si la caché de 30 s aún la devuelve y se selecciona, el popup no se abre y se muestra `scrum_task_not_found` |
| CA12 | Tarea vinculada a un expediente **en papelera**, consulta = su código | No coincide por expediente (sí por título); la descripción no muestra `#código` |
| CA13 | **Muchos resultados** (30 tareas coinciden) | Se devuelven `limit` (5), sin errores. Los grupos anteriores no cambian |
| CA14 | Seleccionar una tarea **desde otra página** (p. ej. Dashboard) | Navega a `/apps/scrumboard?task=ID`, carga el tablero y abre el popup con los datos completos |
| CA15 | Seleccionar una tarea **estando ya en el scrumboard** | No se recarga la página; se abre el popup de esa tarea |
| CA16 | Seleccionar otra tarea con el popup de la anterior cerrado | Se abre la nueva |
| CA17 | **Enlace directo** en una pestaña nueva: `/apps/scrumboard?task=ID` | Tras cargar, se abre el popup |
| CA18 | Enlace directo con un id inexistente, de otro tenant o no numérico (`?task=abc`) | Aviso `scrum_task_not_found` (abc: se ignora en silencio), el query se limpia y el tablero queda normal |
| CA19 | Cerrar el popup abierto desde la búsqueda y después refrescar o pulsar Atrás | El popup no se reabre |
| CA20 | Tarea oculta por el filtro "@me" o por "ocultar finalizadas" | El popup se abre igualmente; los filtros no cambian |
| CA21 | Teclado: ↑↓ hasta la tarea y Enter | Mismo comportamiento que con clic |
| CA22 | Rendimiento | `/api/search` ejecuta como máximo 1 consulta más que antes (verificado con `DB::getQueryLog` en el test) |
| CA23 | Orden de la respuesta | La clave `scrum_tasks` está justo después de `todos` y antes de `trash`; en la UI, las tareas de tablero salen después de las Tareas (Todo) |
| CA24 | Respuestas desordenadas: se escribe `ab`, después `abc`, y la respuesta de `ab` llega después que la de `abc` | Se muestran los resultados de `abc` |
| CA25 | Se cierra la búsqueda (Esc) con una petición en vuelo | Al llegar la respuesta, el desplegable no se reabre ni muestra resultados |

---

## 5. Tests

**Backend: `tests/Feature/GlobalSearchTest.php` (nuevo; hoy no hay tests de búsqueda)**
- Scrum: CA1-CA13 y CA22. CA7 y CA9 son los obligatorios de la DoD (sin permiso → clave ausente; otro tenant → no aparece).
- **Regresión de los grupos existentes** (cubre R15): al menos un test por grupo (`clients`, `cases`, `companions`, `events`, `todos`, `trash`) que fije la forma de la respuesta y el gate de permiso. Sirve de red de seguridad para este cambio y para el de respuestas obsoletas (D8).
- Orden de las claves (CA23): `array_keys($response->json('results'))` contiene `todos`, `scrum_tasks`, `trash` en ese orden.

**Frontend (vitest + @vue/test-utils + happy-dom, ya instalados)**
- `tests/unit/views/scrumBoardTaskQuery.spec.ts`: extraer la lógica a un helper puro (`resolveTaskFromQuery(raw, findTask, fetchTask)`) y probarlo:
  - id válido presente en el store;
  - fallback a la API;
  - 404 → null;
  - `abc` o `-1` → se ignora.
- `tests/unit/components/GlobalSearch.spec.ts`:
  - renderiza la insignia `scrum_task` y "· Finalizada";
  - Enter sobre un resultado de tarea hace `router.push('/apps/scrumboard?task=ID')` (con `searchService` mockeado);
  - CA24: dos promesas de `searchService.search` resueltas en orden inverso → se muestran las de la última consulta (con fake timers);
  - CA25: `close()` con una petición pendiente → `isOpen` sigue en `false` y no hay resultados.
- Manual: CA14-CA21 en navegador (build de producción), modo oscuro y móvil.

---

## 6. Riesgos y regresiones

| Riesgo | Mitigación |
|---|---|
| **DT-17 (aceptado, D1):** la búsqueda filtra por `scrum.view`, pero la API del tablero y la ruta `/apps/scrumboard` siguen abiertas a cualquier usuario del tenant. La búsqueda es **más estricta** que el tablero: un usuario sin `scrum.view` no ve tareas en la búsqueda, pero puede abrir `/apps/scrumboard?task=ID` por enlace directo. | Documentado. DT-17 sigue abierta en `MEMORY.md` con prioridad ALTA. |
| **Sin migración de permisos (aceptado, D10):** `scrum.view` solo existe donde se ejecutó `RolePermissionSeeder`. En un entorno sin él, `can('scrum.view')` es `false` (Spatie no lanza excepción por un permiso inexistente): solo admin/super-admin (bypass `Gate::before`) verían tareas en la búsqueda. | Comprobar antes del despliegue que `scrum.view` existe en staging y producción (`SELECT name FROM permissions WHERE name LIKE 'scrum.%'`). Queda como deuda (G4). |
| `Sidebar.vue:983` usa `scrumboard.view` (no existe). Hoy ese computed no se usa. | No se toca (D7). Queda registrado en deuda técnica. |
| Confusión "Tarea" (Todo) frente a tarea del tablero en la lista plana. | Insignia "Tarea de tablero" con un color distinto (D6). |
| La lista es plana: con 7 grupos de 5, hasta 35 filas en 320 px; las tareas pueden quedar abajo. | Aceptado (D7): se mantiene la estructura actual. Van después de los Todo (D4). |
| El cambio de las respuestas obsoletas (D8) toca un flujo compartido por todos los grupos. | Cambio mínimo y aislado (contador). Tests CA24/CA25 + regresión manual de debounce, Esc y clic fuera. |
| Caché de 30 s: una tarea renombrada o eliminada puede aparecer con datos viejos. | Aceptado (igual que hoy). CA11 cubre el caso de la tarea eliminada. |
| `%` y `_` actúan como comodines también en el nuevo grupo (D5). | Aceptado por coherencia con el resto; no hay riesgo de inyección (son bindings de PDO). |
| `ScrumTaskModal` es un formulario de **edición**: desde la búsqueda, un usuario con `scrum.view` sin `scrum.edit` vería campos editables (preexistente, DT-17). | Fuera de alcance (D1). |

---

## 7. Plan de implementación

1. **Tests de regresión** de `/api/search` para los 6 grupos actuales (en verde antes de tocar nada).
2. **Backend:** bloque `scrum_tasks` en `GlobalSearchService` (después de `todos`) + tests CA1-CA13, CA22 y CA23.
3. **Frontend de búsqueda:** tipo, insignia "Tarea de tablero", "Finalizada" e i18n.
4. **Respuestas obsoletas** en `GlobalSearch.vue` (D8) + `GlobalSearch.spec.ts` (CA24, CA25 y render de la tarea).
5. **Scrumboard:** helper `resolveTaskFromQuery`, `watch` del query, `boardReady`, limpieza del query al cerrar + spec unitario.
6. **QA manual** CA14-CA21 en el build de producción. `npm run build`, `./vendor/bin/phpunit`, `npm test`, `/code-review`, `MEMORY.md`.
7. Registrar en `MEMORY.md` la deuda de `scrum.*` sin migración (G4) y de `Sidebar.vue:983`.

---

## 8. Decisiones (2026-11-30)

| # | Pregunta | Decisión |
|---|---|---|
| D1 | ¿Cerrar la autorización de lectura del tablero (DT-17)? | **No.** Esta spec no la cierra |
| D2 | ¿Incluir tareas finalizadas? | **Sí** (al final, marcadas) |
| D3 | ¿Campos buscables? | **Solo título y código de expediente** |
| D4 | Orden del grupo | **Después de los Todo** (antes de papelera) |
| D5 | ¿Escapar comodines? | **No.** Seguir lo ya implementado, sin modificar el funcionamiento ni la estructura actual (tampoco en el grupo nuevo) |
| D6 | Etiqueta de la insignia | **"Tarea de tablero"** |
| D7 | ¿Lista plana o grupos con cabecera? | **Mantener la lista plana actual**, sin modificar el funcionamiento ni la estructura |
| D8 | ¿Corregir las respuestas obsoletas? | **Sí** |
| D9 | ¿Buscar por id de tarea? | **No** |
| D10 | Permisos `scrum.*` | **No implementar ningún seeder** (ni migración de permisos). Se usa `scrum.view` tal como existe |

Sin preguntas abiertas.
