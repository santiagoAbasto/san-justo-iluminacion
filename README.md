<div align="center">
<img src="docs/readme/banner.svg" alt="San Justo Iluminación — Catálogo de iluminación, pedidos en zona privada y panel comercial" width="100%">
<br/>

**Sitio público de iluminación con catálogo filtrable, zona privada de pedidos y panel administrativo.**

![Laravel](https://img.shields.io/badge/Laravel-12-FF2D20?style=for-the-badge&logo=laravel&logoColor=white)
![React](https://img.shields.io/badge/React-18-61DAFB?style=for-the-badge&logo=react&logoColor=111)
![Estado](https://img.shields.io/badge/estado-sitio_y_panel-0049A0?style=for-the-badge)
![Licencia](https://img.shields.io/badge/licencia-no_especificada-6B7280?style=for-the-badge)
<br/>
![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=flat-square&logo=php&logoColor=white)
![Inertia](https://img.shields.io/badge/Inertia-2-9553E9?style=flat-square)
![TypeScript](https://img.shields.io/badge/TypeScript-strict-3178C6?style=flat-square&logo=typescript&logoColor=white)
![Tailwind](https://img.shields.io/badge/Tailwind_CSS-4-06B6D4?style=flat-square&logo=tailwindcss&logoColor=white)
![Vite](https://img.shields.io/badge/Vite-6-646CFF?style=flat-square&logo=vite&logoColor=white)
![Pest](https://img.shields.io/badge/Pest-3-F02E65?style=flat-square)
</div>

<img src="docs/readme/divider.svg" alt="" width="100%">

## <img src="docs/readme/ic-indice.svg" width="24" height="24" alt=""> Contenido

- [El problema](#-el-problema)
- [La solución](#-la-solución)
- [Funcionalidades](#-funcionalidades)
- [Arquitectura](#-arquitectura)
- [Flujos de trabajo](#-flujos-de-trabajo)
- [Modelo de datos](#-modelo-de-datos)
- [Criterios y decisiones](#-criterios-y-decisiones)
- [Stack](#-stack)
- [Estructura del repo](#-estructura-del-repo)
- [Puesta en marcha](#-puesta-en-marcha)
- [Pruebas y calidad](#-pruebas-y-calidad)
- [Despliegue](#-despliegue)
- [Estado y pendientes](#-estado-y-pendientes)
- [Licencia y autoría](#-licencia-y-autoría)

<img src="docs/readme/divider.svg" alt="" width="100%">

## <img src="docs/readme/ic-problema.svg" width="24" height="24" alt=""> El problema

Una tienda de iluminación con mucho catálogo (líneas, espacios, usos, ambientes y colores) necesita que el cliente encuentre el producto correcto sin recorrer páginas, y que los clientes con cuenta compren con sus precios y condiciones. Cuando los precios, las listas y los pedidos viven en planillas, cada cambio es manual y se repite en varios lugares.

## <img src="docs/readme/ic-solucion.svg" width="24" height="24" alt=""> La solución

San Justo Iluminación es un sitio con catálogo filtrado por espacio, uso, línea, ambiente y código, más una zona privada donde los clientes registrados arman pedidos con sus listas de precios. El panel administrativo mantiene el catálogo, los contenidos y los datos comerciales, e importa productos, precios y clientes desde Excel en segundo plano.

Roles que usa el sistema:

- **Visitante**: navega el catálogo, consulta puntos de venta y envía contacto o postulación laboral.
- **Cliente registrado**: accede a la zona privada, arma su carrito, confirma pedidos, ve listas de precios e información de pago.
- **Administrador**: guard propio (`admin`), gestiona catálogo, contenidos y datos comerciales, y ejecuta importaciones.

## <img src="docs/readme/ic-funcionalidades.svg" width="24" height="24" alt=""> Funcionalidades

**Sitio público**
- Catálogo paginado con filtros por espacio, uso, línea, ambiente y código; filtros dependientes por JSON.
- Detalle de producto con imágenes, colores y búsqueda.
- Localizador de puntos de venta y consulta de localidades.
- Contenido institucional, novedades, recursos, calidad, sliders y banners, con campos en español e inglés.
- Formularios de contacto y postulación laboral con reCAPTCHA y envío de correo.
- Sitemap XML generado.

**Zona privada**
- Registro, inicio de sesión, recuperación de contraseña, verificación de correo, perfil y cambio de contraseña.
- Carrito, pedidos y recompra.
- Listas de precios y márgenes.
- Información de pago y envío por correo del detalle del pedido.

**Administración e importaciones**
- Gestión de productos, imágenes, colores, líneas, espacios, usos, ambientes, marcas y contenidos.
- Importación desde Excel de productos, vendedores, ofertas y precios con colas; los puntos de venta se validan, respaldan y guardan en una sola transacción.

## <img src="docs/readme/ic-arquitectura.svg" width="24" height="24" alt=""> Arquitectura

<p align="center">
  <img src="docs/readme/flujo.svg" alt="Cómo se hace un pedido: carrito, validación, persistencia, correo y panel" width="100%">
</p>

Monolito Laravel: rutas, controladores, validación, Eloquent, correo, colas y acceso a datos viven en el mismo backend. Las vistas Blade sirven el sitio público; React con Inertia sirve las áreas de cliente y administración. No hay microservicios, multi-tenancy ni API versionada independiente.

```mermaid
flowchart TB
    VI(["Visitante"]) --> PUB["Sitio público<br/>Blade"]
    CL(["Cliente registrado"]) --> PRV["Zona privada<br/>React + Inertia"]
    AD(["Administrador"]) --> ADM["Panel<br/>React + Inertia · guard admin"]
    PUB --> C["Controladores<br/>Requests · middleware de locale"]
    PRV --> C
    ADM --> C
    C --> M[("Eloquent<br/>base relacional")]
    C --> Q["Colas<br/>tabla jobs"]
    Q --> J["Jobs de importación<br/>productos · vendedores · precios · ofertas"]
    J --> M
    C --> MA["Correo<br/>pedidos · contacto · postulaciones"]
    C --> RC["reCAPTCHA"]
    C --> ST["Disco público<br/>imágenes y archivos"]
```

## <img src="docs/readme/ic-flujos.svg" width="24" height="24" alt=""> Flujos de trabajo

**Confirmación de un pedido**

```mermaid
sequenceDiagram
    autonumber
    participant C as Cliente
    participant L as Laravel
    participant DB as Base de datos
    participant ML as Correo
    C->>L: Confirma el carrito
    L->>L: Valida sesión, productos y precios vigentes
    L->>DB: BEGIN · crea Pedido y PedidoProducto · COMMIT
    L->>ML: PedidoMail con el detalle
    L-->>C: Confirmación del pedido
```

**Importación de productos desde Excel**

```mermaid
flowchart LR
    A["Administrador<br/>sube el Excel"] --> V["Validación<br/>archivo y columnas"]
    V --> Q["Cola<br/>ImportarProductosDesdeExcelJob"]
    Q --> P["Procesa filas<br/>PhpSpreadsheet"]
    P --> DB[("Productos y relaciones")]
    P --> R["Resultado visible<br/>en el panel"]
```

## <img src="docs/readme/ic-datos.svg" width="24" height="24" alt=""> Modelo de datos

```mermaid
erDiagram
    ESPACIO ||--o{ USO : contiene
    LINEA ||--o{ PRODUCTO : agrupa
    ESPACIO ||--o{ PRODUCTO : clasifica
    USO ||--o{ PRODUCTO : clasifica
    PRODUCTO ||--o{ IMAGENPRODUCTO : tiene
    PRODUCTO }o--o{ AMBIENTE : usa_en
    PRODUCTO }o--o{ COLOR : disponible_en
    LINEA }o--o{ AMBIENTE : aplica_a
    USER ||--o{ PEDIDO : realiza
    PEDIDO ||--o{ PEDIDOPRODUCTO : incluye
    PEDIDOPRODUCTO }o--|| PRODUCTO : referencia
```

Las migraciones definen claves foráneas y borrado en cascada para imágenes y tablas pivote. No hay aislamiento por tenant.

## <img src="docs/readme/ic-criterios.svg" width="24" height="24" alt=""> Criterios y decisiones

| Decisión | Por qué |
|---|---|
| Guards separados para `web` (clientes) y `admin` | Un cliente nunca entra al panel por accidente, ni un administrador queda mezclado con las cuentas de compra. |
| Importaciones en cola | Un Excel grande no bloquea la página ni se corta a mitad de camino por el tiempo de respuesta. |
| Blade para el sitio, React solo en áreas de aplicación | El catálogo público carga rápido y es indexable; la zona privada y el panel tienen la interacción. |
| Precios y márgenes por lista | Un mismo catálogo sirve a clientes con condiciones distintas sin duplicar productos. |
| reCAPTCHA en formularios públicos | Frena el spam en contacto y postulaciones. |
| Build compilado publicado en `public/build` (no versionado como fuente) | El hosting no siempre tiene Node; el build se compila localmente y se sube completo. |

## <img src="docs/readme/ic-stack.svg" width="24" height="24" alt=""> Stack

| Capa | Tecnología | Versión (composer.json / package.json) |
|---|---|---|
| Backend | PHP · Laravel | PHP ^8.2 · Laravel ^12.0 |
| Puente Inertia | `inertiajs/inertia-laravel` · `@inertiajs/react` | ^2.0 · ^2.0 |
| Frontend | React · TypeScript · Tailwind CSS · Vite | React ^18.2 · Tailwind ^4.0 · Vite ^6.0 |
| Componentes | Radix UI · Headless UI · Font Awesome · Alpine.js | varias familias en `package.json` |
| Datos | PhpSpreadsheet (Excel) · Spatie Laravel Sitemap | ^5.9 · ^7.3 |
| Carrito | `anayarojo/shoppingcart` | ^4.2 |
| Protección de formularios | `google/recaptcha` | ^1.3 |
| Pruebas | Pest · PHPUnit | Pest ^3.8 |

## <img src="docs/readme/ic-estructura.svg" width="24" height="24" alt=""> Estructura del repo

```text
app/
├── Console/Commands/   comandos de importación
├── Helpers/            LocaleHelper (idioma de contenidos)
├── Http/Controllers/   sitio, administración, autenticación y zona privada
├── Http/Middleware/    locale, Inertia y accesos
├── Jobs/               importaciones en cola (productos, clientes, vendedores, ofertas, precios, puntos)
├── Mail/               pedidos, contacto, información de pago y postulaciones
└── Models/             Producto, Linea, Espacio, Uso, Pedido, ListaDePrecios, Admin…
database/               migraciones, factories y seeders
resources/css/          estilos Tailwind
resources/js/           páginas y componentes React + Inertia
resources/views/        vistas Blade del sitio público
routes/                 web.php, auth.php, admin_auth.php, settings.php, console.php
config/                 servicios, datos, colas y filesystem
tests/                  Pest (Feature y Unit) y prueba JavaScript del popup de newsletter
docs/production/        documentación de catálogo, rendimiento y newsletter
docs/readme/            assets de este README (SVG)
```

## <img src="docs/readme/ic-arranque.svg" width="24" height="24" alt=""> Puesta en marcha

Requisitos: **PHP 8.2 o superior**, **Composer**, **Node.js con npm** y una base de datos compatible (el ejemplo de entorno usa MySQL).

```bash
composer install
npm ci
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan storage:link
composer run dev             # servidor, cola y Vite
```

Para SSR de Inertia: `composer run dev:ssr`. Para compilar: `npm run build`.

Variables de entorno (nombres, sin valores): `APP_*`, `DB_*`, `MAIL_*` y las claves de reCAPTCHA. Los valores reales no se versionan.

> Nota del repositorio: la migración original tiene comentada la creación de `users`; la migración `2026_09_14_000000_create_users_table_when_missing.php` crea un esquema compatible solo si la tabla falta.

## <img src="docs/readme/ic-pruebas.svg" width="24" height="24" alt=""> Pruebas y calidad

- Pest (unitarias y feature) sobre SQLite en memoria, según `phpunit.xml`. Cubren autenticación, permisos sobre pedidos, subida de archivos, importación de puntos de venta, recuperación y confirmación de contraseña, verificación de correo, dashboard, perfil, filtros públicos, miniaturas del catálogo y popup de newsletter.
- Última ejecución (31 de diciembre de 2026, PHP 8.3 y 8.4): `php artisan test` con **332 pruebas y 2543 aserciones** en verde, más `node --test tests/JavaScript/*.mjs`. GitHub corre todo en cada push a `main` ([tests.yml](.github/workflows/tests.yml)). Con PHP 8.6 fallan por avisos de obsolescencia de las dependencias.
- Además, según la misma documentación: `npm run types`, `npm run build` y chequeo de sintaxis de las vistas Blade compiladas.
- La configuración de tipos de las páginas Inertia antiguas es permisiva; esas comprobaciones no reemplazan una revisión funcional.
- No hay pruebas E2E de navegador versionadas.

## <img src="docs/readme/ic-despliegue.svg" width="24" height="24" alt=""> Despliegue

Las guías de operación están en [`docs/production/`](docs/production) (catálogo, rendimiento y newsletter). Los activos de `public/build` no se versionan como fuente: los cambios en React requieren compilar y publicar el directorio completo, incluido `manifest.json`. Si el hosting no tiene Node.js, se construye localmente y se sube al directorio `build`.

No hay Dockerfile, Compose, despliegue automático ni configuración cloud en el repositorio. Un `git push` corre las pruebas, pero no publica nada: producción se actualiza a mano. Si el cambio toca `routes/`, hay que quitar `bootstrap/cache/routes-v7.php` del servidor o la web sigue con las rutas anteriores.

## <img src="docs/readme/ic-estado.svg" width="24" height="24" alt=""> Estado y pendientes

- **Estado:** el repositorio contiene sitio público, zona privada y panel. Los cambios de diciembre de 2026 (seguridad, puntos de venta, filtro «Uso», búsquedas y recuperación de contraseña) están en producción, con PHP 8.4. Las pantallas de contraseña y los mensajes en español (`fcb5a04`) están en el repositorio, sin desplegar.
- **Zona de clientes:** en producción es un sistema aparte, enlazado desde el menú. La zona privada de este repositorio no es la que usan los clientes.
- **Pendientes detectados:**
  - Falta un control explícito de RBAC granular, CSP, límites de frecuencia globales y escaneo de dependencias. El ingreso ya tiene límite de intentos y las acciones sensibles del panel quedan registradas.
  - No hay pruebas E2E.
  - La configuración de tipos de algunas páginas Inertia es permisiva.
  - El historial reciente muestra ajustes de navegación e idioma; conviene revisar la cobertura de pruebas del catálogo bilingüe.

## <img src="docs/readme/ic-licencia.svg" width="24" height="24" alt=""> Licencia y autoría

Desarrollado por el **Ing. Santiago Abasto**.


Repositorio sin archivo de licencia. Código de uso del cliente San Justo Iluminación; no se distribuye sin autorización. Autoría: no especificada en el repositorio.
