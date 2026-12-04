# Parcial_Final_Incapacidades — Backend

Backend del Sistema Web de Gestión de Incapacidades Médicas, construido con microservicios en PHP 8 + Slim 4 + Eloquent ORM.

| Microservicio | Puerto | Base de datos | Responsabilidad |
|---|---|---|---|
| ms-auth | 8001 | ms-auth | Autenticación |
| ms-empleados | 8002 | ms-empleados | Gestión de empleados |
| ms-incapacidades | 8003 | ms-incapacidades | Gestión de incapacidades |
| ms-seguimiento | 8004 | ms-seguimiento | Seguimiento y trazabilidad |

El frontend está en un repositorio aparte: `frontend-incapacidades`.

## Requisitos

- PHP 8.0.2 o superior (probado con 8.0.30 y 8.2) con la extensión `pdo_mysql`. Se usa Eloquent 9, compatible con PHP 8.0.
- Composer 2.
- MySQL / MariaDB (por ejemplo, XAMPP) con las bases de datos `ms-auth`, `ms-empleados`, `ms-incapacidades` y `ms-seguimiento` ya creadas. Este proyecto **no** crea ni modifica la estructura de las bases de datos.

## Estructura

Cada microservicio sigue el patrón MVC:

```
ms-xxx/
├── app/
│   ├── Config/database.php    # Conexiones Eloquent (propia + solo lectura)
│   ├── Controllers/           # Lógica de cada endpoint y validaciones
│   ├── Middleware/            # Auth (token), CORS, JSON inválido, errores en JSON
│   ├── Models/                # Modelos Eloquent
│   └── Routes/api.php         # Rutas del servicio
├── public/index.php           # Punto de entrada (Slim)
├── composer.json
└── .env.example               # Variables de entorno de ejemplo
```

## Instalación

En cada microservicio (`ms-auth`, `ms-empleados`, `ms-incapacidades`, `ms-seguimiento`):

```bash
composer install
cp .env.example .env
```

Revise en cada `.env` los datos de conexión (`DB_*`, `AUTH_DB_*` y, según el servicio, `EMPLEADOS_DB_*` o `INCAPACIDADES_DB_*`). Por defecto apuntan a MySQL en `127.0.0.1:3306` con usuario `root` sin contraseña.

## Ejecución

Desde la raíz del repositorio, una terminal por servicio:

```bash
php -S 127.0.0.1:8001 -t ms-auth/public
php -S 127.0.0.1:8002 -t ms-empleados/public
php -S 127.0.0.1:8003 -t ms-incapacidades/public
php -S 127.0.0.1:8004 -t ms-seguimiento/public
```

`GET /` en cada servicio indica si está funcionando y si conecta a su base de datos. Se recomienda `127.0.0.1` en lugar de `localhost`: en Windows, `localhost` puede resolver primero a IPv6 y cada petición tarda unos segundos más.

## Autenticación

1. `POST /login` en ms-auth valida usuario (o correo) y contraseña, genera un token aleatorio y marca `sesion_activa = 1`.
2. Las rutas protegidas exigen el header `Authorization: Bearer <token>`.
3. `AuthMiddleware` (presente en los 4 servicios) valida que el token exista, que la sesión esté activa y que el usuario esté activo. También restringe por rol: los módulos de empleados, incapacidades y seguimiento solo admiten `administrador` y `gestion_humana`.
4. `POST /logout` borra el token y marca `sesion_activa = 0`; desde ese momento el token es rechazado en los 4 servicios.

Las contraseñas se verifican con `password_verify`. Si en la base de datos hay una contraseña en texto plano (datos de ejemplo), se acepta una vez y se guarda cifrada con `password_hash`.

Usuarios de los datos de ejemplo: `admin` / `admin123` (administrador) y `gestionhumana` o `gh@empresa.com` / `gh123` (gestión humana).

### ms-auth (puerto 8001)

| Método | Ruta | Descripción |
|---|---|---|
| GET | `/` | Estado del servicio y de la conexión a la base de datos. |
| POST | `/login` | Inicia sesión. Cuerpo: `{"usuario": "admin", "contrasena": "admin123"}` (en `usuario` también se acepta el correo). Devuelve `data.token` y los datos del usuario. 401 si las credenciales son incorrectas, 403 si el usuario está inactivo. |
| POST | `/logout` | Cierra la sesión del token enviado. |
| GET | `/sesion` | Datos del usuario de la sesión actual (requiere token). |

`GET /sesion` existe en los 4 servicios: sirve para comprobar que cada uno reconoce el token.

## Comunicación entre microservicios

Los microservicios **no** se llaman entre sí (no hay peticiones HTTP entre ellos, API gateway ni colas). Cuando un servicio necesita un dato de otro, abre una conexión Eloquent **de solo lectura** a la base de datos correspondiente; los modelos de esas conexiones lanzan una excepción si se intenta guardar o borrar.

| Servicio | Lee (solo lectura) | Para qué |
|---|---|---|
| Los 4 | `ms-auth` | Validar el token y la sesión. |
| ms-incapacidades | `ms-empleados` | Comprobar que el empleado exista y esté activo; mostrar su nombre y buscar por él. |
| ms-seguimiento | `ms-incapacidades`, `ms-auth` | Comprobar que la incapacidad exista y su estado; validar el usuario responsable. |

Cuando un seguimiento cambia el estado de una incapacidad, es el **frontend** quien actualiza ese estado en ms-incapacidades.

## Respuestas y códigos HTTP

Todas las respuestas, incluidos los errores, usan el formato:

```json
{ "ok": true, "mensaje": "Texto descriptivo", "data": {} }
```

| Código | Cuándo |
|---|---|
| 200 / 201 | Operación correcta / registro creado. |
| 400 | El cuerpo enviado no es un JSON válido. |
| 401 | Falta el token, o la sesión no es válida o expiró. |
| 403 | El rol del usuario no tiene permiso, o el usuario está inactivo (login). |
| 404 | El registro o la ruta no existe. |
| 405 | Método HTTP no permitido para la ruta. |
| 409 | Conflicto: cambio de estado no permitido, registro cerrado o duplicado. |
| 422 | Errores de validación; el detalle por campo está en `data.errores`. |
| 500 | Error interno o de base de datos. |

## Endpoints

### ms-empleados (puerto 8002)

Requieren token de un usuario con rol `administrador` o `gestion_humana`.

| Método | Ruta | Descripción |
|---|---|---|
| GET | `/empleados` | Lista empleados. Filtros opcionales: `documento` (coincidencia parcial), `area`, `estado` (`activo`/`inactivo`), `buscar` (nombre, apellido, correo o cargo). |
| GET | `/empleados/areas` | Áreas registradas, para llenar filtros. |
| GET | `/empleados/{id}` | Detalle de un empleado. 404 si no existe. |
| POST | `/empleados` | Registra un empleado. Responde 201. |
| PUT | `/empleados/{id}` | Actualiza información personal, cargo, área y estado. |
| PATCH | `/empleados/{id}/estado` | Activa o inactiva al empleado. Cuerpo: `{"estado": "inactivo"}`. 409 si ya tiene ese estado. |

Ejemplo: `GET /empleados?area=Tecnologia&estado=activo`

Cuerpo de `POST` / `PUT` (JSON):

```json
{
  "nombres": "Ana", "apellidos": "Ruiz", "documento": "55443322",
  "correo": "ana@empresa.com", "telefono": "3105550000",
  "cargo": "Analista", "area": "Calidad", "fecha_ingreso": "2025-03-10",
  "estado": "activo"
}
```

Validaciones: todos los campos son obligatorios (salvo `estado`, que por defecto es `activo`); el documento solo admite números (mínimo 5 dígitos) y no puede repetirse; el correo debe ser válido y no puede repetirse; el teléfono admite de 7 a 20 dígitos; la fecha de ingreso debe ser válida y no futura. Los errores se devuelven con código 422 y el detalle por campo en `data.errores`.

### ms-incapacidades (puerto 8003)

Requieren token de un usuario con rol `administrador` o `gestion_humana`.

| Método | Ruta | Descripción |
|---|---|---|
| GET | `/incapacidades` | Lista incapacidades (las más recientes primero), con los datos básicos del empleado. |
| GET | `/incapacidades/catalogos` | Tipos y estados permitidos, para llenar filtros y formularios. |
| GET | `/incapacidades/{id}` | Detalle de una incapacidad. 404 si no existe. |
| POST | `/incapacidades` | Registra una incapacidad. Responde 201. Siempre inicia en estado `registrada`. |
| PUT | `/incapacidades/{id}` | Edita fechas, tipo, diagnóstico, entidad médica y observaciones (el empleado no se cambia). Recalcula los días. 409 si está rechazada o finalizada. |
| PATCH | `/incapacidades/{id}/estado` | Cambia el estado según el flujo permitido. Cuerpo: `{"estado": "en_revision"}`. |
| PATCH | `/incapacidades/{id}/finalizar` | Finaliza una incapacidad aprobada. |

Filtros opcionales de `GET /incapacidades`:

| Parámetro | Descripción |
|---|---|
| `empleado_id` | Id exacto del empleado. |
| `empleado` | Nombre, apellido o documento del empleado (coincidencia parcial). |
| `estado` | `registrada`, `en_revision`, `aprobada`, `rechazada` o `finalizada`. |
| `tipo` | `enfermedad_general`, `accidente_laboral`, `licencia_medica` o `incapacidad_temporal`. |
| `fecha_desde`, `fecha_hasta` | Incapacidades que se cruzan con ese rango (formato `AAAA-MM-DD`). |

Ejemplo: `GET /incapacidades?empleado=laura&estado=en_revision`

Para mostrar el nombre del empleado y buscar por él, ms-incapacidades usa una conexión **de solo lectura** (`empleados`, variables `EMPLEADOS_DB_*`) a la base de datos de ms-empleados. Nunca modifica esa base de datos.

Cuerpo de `POST /incapacidades` (JSON):

```json
{
  "empleado_id": 1, "fecha_inicio": "2026-07-01", "fecha_fin": "2026-07-03",
  "tipo": "enfermedad_general", "diagnostico_general": "Gripa",
  "entidad_medica": "EPS Salud", "observaciones": "Opcional"
}
```

Validaciones:

- Todos los campos son obligatorios, salvo `observaciones`.
- El empleado debe existir y estar activo.
- Las fechas deben ser válidas (`AAAA-MM-DD`) y la de fin no puede ser anterior a la de inicio (máximo 180 días).
- El tipo debe ser uno de los del catálogo.
- No se permiten incapacidades del mismo empleado con fechas que se crucen (las rechazadas no cuentan).
- `dias_incapacidad` se calcula automáticamente contando el día inicial y el final (del 01/06 al 05/06 = 5 días).

Los errores se devuelven con código 422 y el detalle por campo en `data.errores`.

Flujo de estados de una incapacidad:

| Estado actual | Puede pasar a |
|---|---|
| `registrada` | `en_revision`, `rechazada` |
| `en_revision` | `aprobada`, `rechazada` |
| `aprobada` | `finalizada` |
| `rechazada`, `finalizada` | Ninguno (estado cerrado: ya no se puede editar) |

Un cambio no permitido responde 409 e indica los estados válidos en `data.estados_permitidos`. Cada incapacidad devuelta incluye `estados_siguientes`, para que el frontend muestre solo las acciones válidas.

### ms-seguimiento (puerto 8004)

Requieren token de un usuario con rol `administrador` o `gestion_humana`.

| Método | Ruta | Descripción |
|---|---|---|
| GET | `/seguimientos` | Lista general (los más recientes primero). Filtros opcionales: `incapacidad_id`, `estado`, `usuario` (coincidencia parcial), `fecha_desde`, `fecha_hasta`. |
| GET | `/seguimientos/incapacidad/{id}` | Historial de una incapacidad en orden cronológico. 404 si la incapacidad no existe. |
| POST | `/seguimientos` | Registra un seguimiento de una incapacidad. Responde 201. |

En el historial, cada seguimiento incluye `responsable_nombre` (nombre del usuario, leído de ms-auth), `estado_anterior` y `cambio_estado` (si cambió el estado respecto al seguimiento anterior). También se devuelve el estado actual de la incapacidad en `data.incapacidad`.

Cuerpo de `POST /seguimientos` (JSON):

```json
{
  "incapacidad_id": 2, "fecha": "2026-06-09",
  "comentario": "Soportes validados, se aprueba", "estado": "aprobada",
  "usuario_responsable": "admin"
}
```

Validaciones:

- `incapacidad_id`, `comentario` (mínimo 5 caracteres) y `estado` son obligatorios.
- La incapacidad debe existir.
- `fecha` es opcional (por defecto, hoy); debe ser válida y no futura.
- `usuario_responsable` es opcional (por defecto, el usuario de la sesión); debe existir y estar activo en ms-auth.
- El estado debe ser el estado actual de la incapacidad (seguimiento solo de comentario) o uno de los estados a los que puede pasar según el flujo.

La respuesta incluye `estado_anterior` y `cambia_estado`. Si `cambia_estado` es `true`, el frontend actualiza el estado de la incapacidad llamando a `PATCH /incapacidades/{id}/estado` (o `/finalizar`) de ms-incapacidades, porque los microservicios no se comunican entre sí.

ms-seguimiento consulta en **solo lectura** la BD de ms-incapacidades (conexión `incapacidades`, variables `INCAPACIDADES_DB_*`) para validar la incapacidad, y la de ms-auth para validar el usuario responsable.
