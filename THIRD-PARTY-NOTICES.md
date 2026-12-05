# Avisos de terceros

Exclie Hospital se distribuye bajo la licencia AGPL-3.0 (archivo `LICENSE`). Este repositorio no trae versionados
binarios de programas, fuentes tipográficas ni bibliotecas de terceros; sí trae algunos datos, certificados públicos y
fragmentos que no son del proyecto, y cada uno conserva su propia licencia o condiciones, que se resumen aquí. Lo que
se baja con `composer install` y `npm ci` no está versionado: su lista completa, con la licencia que declara cada
paquete, está en `sbom/exclie-hospital.cdx.json` (CycloneDX).

## 1. Datos y catálogos oficiales

### Guía SINBA GIIS-B002 (Egresos Hospitalarios)

`app/Domain/Compliance/Sinba/` transcribe, como datos, el orden de las 82 variables, los catálogos enumerados en el
diccionario de la guía GIIS-B002 de la Dirección General de Información en Salud (DGIS) y su lista de «palabras
inválidas» para los campos de especificación. El repositorio no incluye la guía, sus anexos ni los catálogos externos
que cita (entidades, municipios, establecimientos); se obtienen de la DGIS.

### Catálogos del SAT

`app/Domain/Billing/SatCatalog.php` trae un subconjunto de los catálogos del CFDI 4.0 que publica el Servicio de
Administración Tributaria (régimen fiscal, uso del CFDI, formas de pago y similares). Los datos de prueba usan el RFC
genérico de pruebas que publica el SAT.

### Certificados públicos del SAT (e.firma)

`resources/certs/sat/` guarda, sin modificar, los certificados públicos de las autoridades certificadoras de la
e.firma (AC5, AC6 y AC7) y de su servicio OCSP, tomados del paquete que publica el SAT; su `README.md` dice de dónde y
con qué huella. Son certificados públicos, no llaves privadas. Cuando el SAT publique una autoridad nueva, cada
instalación agrega su certificado ahí.

### Certificados de prueba del SAT

`tests/fixtures/efirma/` trae los certificados (e.firma y sello digital), la llave y la contraseña de PRUEBA que el SAT
publica para el RFC ficticio AAA010101AAA, tal como los distribuye el proyecto `phpcfdi/credentials` (licencia MIT,
<https://github.com/phpcfdi/credentials>). No pertenecen a ninguna persona, la e.firma de prueba ya venció y solo los
usan las pruebas automáticas.

### LOINC

`database/seeders/HospitalLabCatalogSeeder.php` asigna a 17 analitos de la demostración su código LOINC (15 códigos
distintos; solo el código, sin los nombres ni otros campos de la tabla LOINC) y su unidad UCUM.

This material contains content from LOINC (<https://loinc.org>). LOINC is copyright Regenstrief Institute, Inc. and
the Logical Observation Identifiers Names and Codes (LOINC) Committee and is available at no cost under the license
at <https://loinc.org/license>. LOINC® is a registered United States trademark of Regenstrief Institute, Inc.

Quien amplíe el catálogo con más contenido de LOINC debe revisar las condiciones de esa licencia. Las unidades siguen
el código UCUM (Unified Code for Units of Measure, Regenstrief Institute), que se usa sin copiar su tabla.

### Clasificación Internacional de Enfermedades (CIE-10 y CIE-11)

Los catálogos **no vienen** en el repositorio (ver README, «Catálogos de diagnósticos»). La CIE-11 es de la
Organización Mundial de la Salud y se distribuye con licencia CC BY-ND 3.0 IGO (<https://icd.who.int>); la CIE-10 la
publican la OMS y, en español, la Organización Panamericana de la Salud. Los datos de demostración y las pruebas usan
unos cuantos códigos y títulos sueltos de ambas clasificaciones como ejemplo.

### Escalas clínicas

El sistema calcula escalas publicadas en la literatura médica (por ejemplo Aldrete, PADSS, Caprini y la clasificación
ASA) a partir de lo que captura el personal. Urgencias clasifica en cinco niveles de prioridad con un color y un tiempo
objetivo cada uno; no reproduce los diagramas ni los discriminadores de ningún sistema de triage con licencia. Su uso
clínico es responsabilidad de cada instalación.

## 2. Código derivado de proyectos con licencia MIT

- **Esqueleto de Laravel** (`laravel/laravel`, MIT): la estructura base de la aplicación (`artisan`, `bootstrap/`,
  `public/index.php`, buena parte de `config/`) y la vista por omisión `resources/views/welcome.blade.php`, que trae
  incrustada una hoja de estilos compilada de Tailwind CSS v4.0.7 (MIT).
- **Componentes de interfaz** (`resources/js/Components/ui/` y `resources/js/lib/utils.js`): siguen el patrón de
  shadcn-vue (MIT, <https://github.com/unovue/shadcn-vue>), adaptados al sistema de diseño del proyecto.

Texto de la licencia MIT: <https://opensource.org/license/mit>.

## 3. Dependencias que se instalan aparte

Se bajan con Composer y npm y no están versionadas. Algunas tienen licencias que piden algo al redistribuir:

- LGPL: `dompdf/dompdf` (LGPL-2.1-only), `dompdf/php-font-lib` (LGPL-2.1-or-later) y `dompdf/php-svg-lib`
  (LGPL-3.0-or-later), con las que se generan los PDF; y los binarios de `libvips` de `@img/sharp-*`
  (LGPL-3.0-or-later), que usa la cadena de compilación del frontend.
- MPL-2.0: `lightningcss` y sus binarios por plataforma (compilador del frontend).
- OFL-1.1: las fuentes que empaqueta el frontend (`@fontsource/figtree`, `@fontsource/baloo-2`,
  `@fontsource/open-sans`, `@fontsource/geist-sans`, `@fontsource/geist-mono` y `geist`).
- CC-BY-4.0: `caniuse-lite` (datos de compatibilidad de navegadores que usa la compilación).
- `nette/schema` y `nette/utils`, con licencia a elegir entre BSD-3-Clause, GPL-2.0 y GPL-3.0.
- Apache-2.0 y BSD-3-Clause: `google/cloud-kms`, `google/cloud-storage` y las bibliotecas de Google y gRPC que
  arrastran (custodia opcional de la e.firma y disco opcional de archivos).

La licencia de cada paquete es la que declara su archivo de bloqueo (`composer.lock`, `package-lock.json`).

## 4. Documentos de terceros que no vienen

- **Formatos de aseguradoras:** cada instalación pone los suyos (README, «Configurar el hospital»). Los de
  `tests/fixtures/insurance-templates/` son ficticios.
- **Logotipos y tipografías de un hospital:** cada instalación configura los suyos (`config/brand.php`).
- **Capturas de pantalla y PDF de los manuales:** cada instalación genera los suyos (`resources/manuales/`).

## 5. Servicios externos opcionales

- **Gemini** (Google) y **Claude** (Anthropic, directo o por Vertex AI): funciones de IA de apoyo, con la llave de
  cada instalación.
- **SAT:** consulta OCSP del estado de las e.firma (`SIGNING_OCSP_URL`).
- **Prestador de servicios de certificación (NOM-151):** sellado de tiempo RFC 3161, si la instalación lo contrata.
- **Google Cloud KMS:** custodia opcional de la llave maestra de la e.firma.
- **Facturapi:** timbrado de CFDI con la cuenta y los certificados de cada emisor.
- **Stripe:** recarga de créditos de IA con tarjeta.
- **Google Cloud Storage:** disco opcional para los archivos del expediente.
- **Meilisearch:** motor de búsqueda opcional, instalado aparte.

Usarlos queda sujeto a los términos de cada proveedor, y enviarles datos de pacientes, a la normativa de protección
de datos que aplique a cada instalación.
