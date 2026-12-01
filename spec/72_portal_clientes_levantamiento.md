---
tipo: analisis
numero: 72
modulo: Portal de Clientes
dominio: CLNT/DOCS/AUTH
estado: ANALISIS
tags: [analisis, portal-clientes, ingenieria-inversa, onis]
relacionados:
  - "[[08_permisos_clientes_acompanantes_roles|Spec 08]]"
  - "[[14_ciclo_de_vida_checklist_dinamico|Spec 14]]"
  - "[[46_workflows_dinamicos_motor_etapas|Spec 46]]"
  - "[[60_boveda_ircc|Spec 60]]"
  - "[[70_crud_case_types_clonacion_cascada|Spec 70]]"
---
# Levantamiento: Portal de Clientes Onis (ingeniería inversa)

**Fecha:** 2026-11-25 · **Fuente:** `onisimmigration.com/portal` (admin + vista cliente), v1.3 (2026-11-09)
**Método:** recorrido de solo lectura con sesión de administrador. No se envió ningún formulario ni se descargó nada. Los campos se infieren del HTML (`name`, tipo, `required`, opciones). No se incluyen datos personales de clientes.
**Objetivo:** base para los specs del componente "Acceso de clientes" de VITE-IT (§6).

---

## 1. Visión general

| Aspecto | Onis |
|---|---|
| Tecnología | PHP clásico, una página por pantalla, `POST` con campo `accion` (sin API) |
| Áreas | `/portal/admin/*` (equipo Onis) y `/portal/client/*` (cliente) |
| Idiomas | ES / FR / EN (selector `?lang=` en el portal cliente; idioma preferido por cliente) |
| Autenticación cliente | Correo + contraseña. **Sin "olvidé mi contraseña"**: el admin la resetea |
| Unidad de trabajo | El **cliente** = un expediente (1 trámite). Personas adicionales = "miembros/dependientes" |
| Almacenamiento | Archivos en el propio portal, con cuota visible (`567 Mo / 40 960 Mo`) |

## 2. Área de administración

### 2.1 Clientes (`clientes.php`) — página inicial
- **Alerta global:** "N cuestionario(s) pendiente(s) de descargar". Lista cliente — cuestionario, con marca **(modificado)** si el cliente editó respuestas tras una descarga. Enlaza al tab Cuestionarios del cliente.
- **Indicador de almacenamiento** usado/total del portal.
- **Crear cliente** (`accion=crear`):

| Campo | Tipo | Req. | Notas |
|---|---|---|---|
| `nombre_completo` | text | ✔ | |
| `correo` | email | ✔ | Es el usuario de inicio de sesión |
| `telefono` | text | | |
| `referencia` | text | | Nº de expediente interno (ej. `F001362479`) |
| `idioma` | select | | Español / Français / English |

- **Listado:** columnas Nombre (+ trámite como subtítulo), Correo, Idioma, Estado (Activo/Inactivo), Acciones. Filtro "Mostrar inactivos también".
- **Acciones por fila:** `resetear` (resetear clave, con confirmación) y `cambiar_estado` (activar/desactivar acceso).

### 2.2 Ficha del cliente — 6 pestañas
`Documentos` · `Cuestionarios` (badge pendientes) · `Evidencia de la relación` · `Comunicaciones` · `Hoja de control` · `Ver como el cliente`

#### a) Documentos (`subir_documento.php?id=`)
- **Tipo de trámite** del expediente (`actualizar_tramite`, select del catálogo, ver §2.3). Al elegir o cambiar el trámite se **añaden automáticamente** al checklist los documentos que faltan de ese trámite; **nunca se elimina nada**.
- **Subir documento suelto** de Onis para el cliente, sin categorizar. El cliente lo ve en "Documentos enviados por Onis".
- **Miembros del expediente** (`agregar_dependiente`): `nombre_dependiente`, `parentesco_dependiente` (texto libre), `cargar_checklist` (checkbox "cargar de una vez la lista completa del trámite").
- **Checklist de documentos** (N ítems, progreso "x/N con archivo · %"), **agrupado por persona** (titular + miembros):
  - "📋 Cargar lista del trámite (N faltantes)" por miembro (`cargar_checklist_miembro`).
  - Por ítem: nombre, nota de ayuda (ej. "página principal", "país de origen"), contador de archivos, **Retirar** (`eliminar_item_checklist`) y subida múltiple (`subir_checklist`: `documentos_checklist[]`, `.pdf .jpg .jpeg .png .doc .docx`).
  - **Agregar ítem** (`agregar_item_checklist`): desde el catálogo, o ítem nuevo (`nombre_item`, `notas_nuevo`). Para un ítem nuevo pregunta si se añade al catálogo y si se incluye por defecto en trámites (`tramites_nuevo[]`), o si es solo para este expediente.

#### b) Cuestionarios (`cuestionarios.php?id=`)
- **Dependientes** (`agregar_dependiente`): nombre + `parentesco` select (Cónyuge, Hijo/a, Hijastro/a, Otro). ⚠ Es inconsistente con el texto libre de la pestaña Documentos.
- **Asignar cuestionario** (`asignar`): `tipo_cuestionario` + `dependiente_id` ("Solicitante principal / Expediente completo" o un dependiente).
- **Catálogo de cuestionarios (12):**
  1. Residencia Temporal (visitante, trabajo, estudios)
  2. Información Familiar
  3. Historial de Viajes
  4. Residencia Permanente (IMM 0008)
  5. RP – Garante/Cosignatario (IMM 1344)
  6. RP – Información sobre la relación (IMM 5532)
  7. RP – Tarjeta de RP / TVRP (IMM 5444)
  8. Antécédents / Déclaration (IMM 5669)
  9. PEQ – Diplomas
  10. PEQ – TET
  11. Documento de Viaje – Apátrida/Protegido (PPTC 191/193)
  12. CAQ para estudios (MIFI)
- **Listado:** Cuestionario · Para · Estado · Asignado (fecha) · Completado (fecha y hora) · Acciones.
- **Estados observados:** `Pendiente — aún no completado` → `Completado — sin descargar` → descargado; marca `modificado` si el cliente vuelve a editar.
- **Acciones:**
  - Revisar (vista visual de solo lectura con "Imprimir / Guardar como PDF")
  - Ver respuestas
  - Descargar PDF, que probablemente marca el cuestionario como descargado
  - Editar dependiente
  - Retirar (`retirar`)
- **Formato del cuestionario** (muestra: *Historial de Viajes*):
  - Formulario de varios pasos (Siguiente / Atrás) con listas repetibles ("+ Añadir viaje", "+ Añadir hijo(a)").
  - Casillas de exclusión ("Ningún viaje", "No tengo esposo(a)…").
  - Campos propios de ese cuestionario: Desde/Hasta (AAAA-MM), Duración (días), País visitado, Ciudades visitadas, Objetivo del viaje (Turismo, Negocios, Estudios, Formación/Pasantía, Trabajo, Visita familiar, Otro), Detalles.
  - Cierra con una **declaración**: nombre completo del declarante y casilla "Declaro que la información… es completa".
  - El cliente puede seguir **editando respuestas** después de enviar.

#### c) Evidencia de la relación (`evidencia_relacion.php?id=`) — para patrocinio de cónyuge o pareja
- **Módulo activable por cliente** (`activar_modulo` / `desactivar_modulo`): el cliente solo lo ve si está activo.
- **Subir fotos** (`subir_fotos`): elegir un grupo/collage existente o crear uno nuevo (`grupo`, `grupo_nuevo`), `fotos[]` en `.jpg .jpeg .png`, arrastrar o pegar (Ctrl+V). Se optimizan al subirlas.
- **Galería** con filtros por grupo (ej. "General", "Mariage") y contador "N con datos pendientes".
- **Campos por foto:**

| Campo | Tipo | Quién lo llena |
|---|---|---|
| `grupo` | select | Admin |
| `fecha` | date | Cliente (el admin puede editarla) |
| `lugar` | text | Cliente (el admin puede editarlo) |
| `descripcion` | textarea | Cliente; el admin la edita para traducir y puede "Restaurar texto original del cliente" |
| `personas` | text | Cliente ("¿quiénes más aparecen?"); el admin activa la pregunta con `otras` |
| `incluir` | checkbox | Admin: incluir en el collage |
| `oculta` | checkbox | Admin: ocultar la foto al cliente |
| `zoom`, `posicion` | range / hidden | Admin: encuadre en el collage ("Foto completa", "Llenar el marco"), rotar ⟲ ⟳ |

- **Acciones masivas:** seleccionar todas, mover a otro grupo, eliminar seleccionadas, vaciar todas las fotos del caso.
- **Generar collage** por grupo, en Français o English (`idioma_collage`): "Guardar y generar collage →".

#### d) Comunicaciones (`evidencia_comunicaciones.php?id=`) — **solo interno**
- Capturas de WhatsApp, redes y llamadas como prueba de la relación. **El cliente no ve este módulo.**
- Se suben por grupos (`grupo_nuevo`, `fotos[]` `.jpg .png`) con poca compresión para que el texto se lea; existe la acción "Reducir peso".

#### e) Hoja de control (`hoja_control.php?id=&p=`) — **solo interno**, una por persona del expediente
Modos: **Revisión** · **Llenado IRCC** · **Imprimir**.
- **Formularios IRCC** (`guardar_formularios`):
  - Casilla por formulario, con su idioma (Français/English) y el cuestionario del cliente que lo alimenta.
  - Agrupados por familia:
    - Residencia temporal: IMM 5257
    - Residencia permanente: IMM 0008, 5669, 5406
    - Patrocinio: IMM 5532, 1344
    - Tarjeta RP: IMM 5444
    - Otros: IMM 5645, 5562…
- **Documentos a capturar:** cada uno puede marcarse "No aplica" (`no_aplica`); "+ Agregar documento".
- **Datos del caso completados por Onis** (`guardar_manuales`): `uci`, `idioma_servicio` (English/Français), `residencia_estatus` (Ciudadano, Residente permanente, Visitante, Trabajador, Estudiante, Otro), `residencia_desde`, `residencia_hasta`.
- **Cuestionarios del cliente:** su estado.
- **Etapas del expediente** (ej. 0/25):
  - Plantilla por trámite (`etapas_plantilla`, incluye "General (Feuille de contrôle)").
  - Por etapa: estado / No aplica, nombre, fecha, nota, subir, eliminar.
  - "+ Agregar" etapa nueva.
- **Seguimiento** de todo el expediente (`guardar_seguimiento`): tres textareas — *En attente du client*, *En attente CRCIC*, *Ne pas oublier*.
- **Registro de comunicaciones** (`agregar_registro`): `fecha`, `canal` (Courriel, WhatsApp, Téléphone, En personne, Portail, Autre), `texto`.

#### f) Ver como el cliente (`../client/dashboard.php?vista_admin=ID`)
Suplantación de **solo lectura**: un banner indica "Vista de Onis — solo lectura… Ningún cambio se guarda", con botón "Cerrar vista".

### 2.3 Catálogo de documentos (`documentos_catalogo.php`)
- **Tipos de trámite** (`crear_tramite`: `nombre_tramite`). Hay 15:
  - Visitante: Prolongación de estatus, Nueva TRV
  - Patrocinio: Cónyuge/Pareja, Hijo/a dependiente, Padres y abuelos
  - Permiso de trabajo: PGWP, LMIA, Abierto
  - Permiso de estudios: Nuevo, Prolongación
  - PEQ: Trabajador calificado, Egresado québécois
  - Otros: Documento de viaje, CAQ études, RP – Trabajador calificado
- **Documentos del catálogo** (`crear_documento`: `nombre`, `notas`, `tramites[]`). Hay **71**; se pueden activar o desactivar (`alternar_activo`).
- **Matriz documento × trámite** con casillas; el cambio se aplica al instante (`alternar_asociacion`).

### 2.4 Administradores (`administradores.php`)
- Crear (`nombre_completo`, `identificador` email), resetear clave, eliminar. Listado: Nombre, Correo, Creado.
- No hay roles: todos los administradores son iguales. La excepción es "Registre fiducie", que solo ven los admins con permiso "Fiducie".

### 2.5 Herramientas (`herramientas.php`) — fuera del alcance del portal de clientes
- **Foto IRCC:** recorte a 35×45 mm (residencia temporal) o 50×70 mm (residencia permanente), guías de cabeza y fondo blanco con IA. Se procesa en el navegador.
- **Blanqueador de escaneos:** quita el fondo de PDF e imágenes y genera un PDF liviano. En el navegador.
- **Compresor de PDF:** reduce a 1, 2 o 4 MB para los portales de IRCC y MIFI. En el navegador.
- **Registre fiducie:** cuenta en fideicomiso por cliente, conciliación mensual en el formato del CCIC e importación desde QuickBooks.

## 3. Área del cliente (`/portal/client/*`)

| Pantalla | Contenido |
|---|---|
| `login.php` | Correo + contraseña, selector ES/FR/EN. Sin recuperación de contraseña |
| `dashboard.php` — **Mis documentos** (badge con faltantes) | Bienvenida. **Checklist** con pestañas por persona (Titular, Hijo/a, Cónyuge… con contador x/y) y progreso "x de N con archivo · %". Por ítem: estado (✓ y "N archivo(s)"), nota, lista de archivos (nombre, tamaño, fecha) con **Descargar**, y subida múltiple. **Otros documentos**: subida libre (`document`). **Documentos enviados por Onis** (solo descarga, `telecharger.php?doc=`) |
| `cuestionarios.php` — **Mis cuestionarios** (✓ si todo está completo) | Tabla Nombre · Para (persona) · Estado; acción "Completar" o **Editar respuestas** (`cuestionario_llenar.php?asignacion=`) |
| `evidencia_relacion.php` — **Evidencia de la relación** (solo si está activado; badge con fotos pendientes) | Fotos agrupadas: "Complete la fecha, el lugar y una breve descripción de cada foto". Contador "Aún le faltan N foto(s)". Tarjeta por foto: fecha, lugar, descripción y "¿Quiénes más aparecen?". `guardar_evidencia` |

El cliente **no** ve: Comunicaciones, Hoja de control, etapas, notas internas ni fotos marcadas `oculta`.

## 4. Modelo de datos inferido

```
admin(id, nombre_completo, email, password, permisos[fiducie], created_at)
tramite(id, nombre, activo)                                   ≈ VITE-IT case_types
documento_catalogo(id, nombre, notas, activo)
tramite_documento(tramite_id, documento_id)                   matriz N:M
cliente(id, nombre_completo, email(login), password, telefono, referencia,
        idioma[es|fr|en], estado[activo|inactivo], tramite_id,
        evidencia_activa:bool)                                ≈ client + case + user
miembro(id, cliente_id, nombre, parentesco)                   ≈ companions
checklist_item(id, cliente_id, miembro_id?, documento_catalogo_id?, nombre, notas)
archivo(id, checklist_item_id? | cliente_id, origen[cliente|onis|otro],
        nombre, tamaño, mime, created_at)
cuestionario_tipo(id, codigo, nombre, formulario_imm?)       definición de campos/pasos
asignacion(id, cliente_id, miembro_id?, tipo_id, estado, asignado_at,
           completado_at, descargado_at, modificado:bool, respuestas JSON)
foto_evidencia(id, cliente_id, grupo, fecha, lugar, descripcion,
               descripcion_original, personas, preguntar_personas:bool,
               incluir_collage:bool, oculta:bool, zoom, posicion, rotacion)
captura_comunicacion(id, cliente_id, grupo, archivo)           interno
hoja_control(cliente_id, persona_id, formularios{imm: idioma}, uci,
             idioma_servicio, residencia_estatus, residencia_desde, residencia_hasta)
etapa(id, cliente_id, nombre, estado[pendiente|hecho|no_aplica], fecha, nota, orden)
seguimiento(cliente_id, en_attente_client, en_attente_crcic, ne_pas_oublier)
registro_comunicacion(id, cliente_id, fecha, canal, texto)
```

## 5. Mapeo contra VITE-IT

| Funcionalidad Onis | VITE-IT hoy | Brecha |
|---|---|---|
| Cuenta de cliente (login) | `clients.user_id` + rol `cliente` (Spec 08); auth Sanctum SPA, sesión única, 2FA | Falta: área SPA del cliente, invitación/activación, reset de contraseña self-service, aislamiento "solo mis expedientes" |
| Tipo de trámite | `case_types` (Spec 70, CRUD + clonación) | Equivalente |
| Miembros / dependientes | `companions` (Specs 58, 59, 64, 69) | Equivalente (más rico) |
| Catálogo de documentos × trámite + checklist documental por persona | `case_tasks` = checklist de **tareas** (Spec 14), no de documentos requeridos | **Nuevo:** catálogo de requisitos, matriz con case_type, ítems por persona enlazados a archivos |
| Archivos subidos / compartidos | `documents` + `document_folders` + storage cloud (OneDrive/Drive/SharePoint), antivirus | Falta: visibilidad hacia el cliente (compartido sí/no), subida desde el portal, origen del archivo |
| Cuestionarios IMM | — | **Nuevo:** motor de cuestionarios (definición, asignación, llenado, estados, PDF, "modificado") |
| Evidencia de la relación + collage | — | **Nuevo** |
| Capturas de comunicaciones (interno) | `documents` (podrían ser una carpeta) | Parcial |
| Etapas del expediente | `workflow_stages` / `case_stages` (Spec 46) | Equivalente |
| Seguimiento / registro de comunicaciones | `activity_log`, `events`, todos | **Nuevo:** registro manual por canal y las 3 notas de seguimiento |
| Hoja de control / formularios IRCC / UCI | Bóveda IRCC (Spec 60) guarda credenciales | **Nuevo:** formularios IMM por persona, idioma, datos del caso |
| Ver como el cliente | — | **Nuevo:** suplantación de solo lectura |
| Alerta "cuestionarios pendientes de descargar" | Dashboard con widgets (Spec 61) | Nuevo widget |
| Idioma preferido del cliente | i18n es/en/fr en la UI del equipo | Falta: idioma del cliente y emails o portal en ese idioma |
| Herramientas (foto, PDF, fiducie) | — | Fuera de alcance |

## 6. Propuesta de specs (pendiente de aprobación)

Orden sugerido por dependencias. El 73 es **feature grande con datos sensibles**: requiere análisis previo con `architect` + `cybersecurity` (CLAUDE.md).

| # | Spec | Contenido | Tipo |
|---|---|---|---|
| 73 | Portal de Clientes — Fundación y acceso | Área SPA `/portal` con layout propio. Invitación por email y activación de cuenta. Login, reset de contraseña self-service, idioma del cliente. Policies: el cliente solo ve sus expedientes y los de sus companions. Activar/desactivar acceso. "Ver como el cliente" de solo lectura con auditoría | Grande |
| 74 | Catálogo de documentos requeridos × tipo de expediente | Catálogo por tenant, matriz con `case_types`, carga automática al asignar o cambiar el tipo (sin borrar nunca), ítems por persona, ítems ad hoc con opción de añadirlos al catálogo, "No aplica", progreso | Mediano |
| 75 | Portal: Mis documentos | El cliente sube archivos a los ítems del checklist y a "Otros documentos" (pasando por el storage y antivirus existentes). Documentos que la firma comparte con el cliente. Descarga. Badges de faltantes. Notificación al equipo | Mediano |
| 76 | Motor de cuestionarios | Definiciones versionadas (JSON schema: pasos, campos, repetibles, exclusiones, declaración). Asignación a persona. Llenado con autoguardado. Estados (pendiente, completado, descargado, modificado). Revisión, PDF, widget de pendientes. Los 12 cuestionarios se cargan como datos | Grande |
| 77 | Evidencia de la relación | Módulo activable por expediente. Fotos por grupo con metadatos completados por el cliente, traducción con el original conservado, ocultar al cliente, encuadre y generación del collage (PDF FR/EN) | Mediano |
| 78 | Seguimiento interno del expediente | Registro de comunicaciones (fecha, canal, texto), las 3 notas de seguimiento, capturas internas. Formularios IMM por persona e idioma, y UCI y estatus de residencia (hoja de control) | Mediano |

## 7. Preguntas abiertas para el usuario

1. **Alcance:** ¿VITE-IT debe **reemplazar** el portal Onis (y migrar sus datos y archivos) o convivir con él? Si se migra, hace falta un spec de migración.
2. **Quién entra al portal:** ¿solo el cliente titular, o también companions adultos con su propia cuenta? Onis usa una sola cuenta por expediente.
3. **Multi-tenant:** ¿cada firma tiene su portal con su branding (TenantBranding ya existe) en un subdominio o ruta propia?
4. **Notificaciones:** Onis no muestra emails. ¿Notificar al cliente (documento solicitado, cuestionario asignado) y al equipo (archivo subido, cuestionario completado)?
5. **Cuestionarios:** ¿se replican los 12 de Onis tal cual? Para especificarlos hace falta extraer el contenido completo de cada uno (solo se analizó *Historial de Viajes*). ¿Se rellena automáticamente el PDF oficial de IRCC o se genera un PDF propio?
6. **Prioridad:** sugerencia MVP = 73 + 74 + 75. Después, 76, 77 y 78.
7. **Herramientas** (foto IRCC, compresor de PDF, fiducie): ¿quedan fuera, o se planifican como specs aparte?
