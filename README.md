# Exclie Hospital

Exclie Hospital es un sistema de información hospitalaria (HIS) para hospitales generales: admisión, urgencias con
triage, hospitalización por cama, quirófano, consulta externa, laboratorio, banco de sangre, dietas, interconsultas,
expediente clínico, enfermería, inventario y farmacia, cobro, caja, facturación CFDI, documentos firmados con e.firma
y un portal para pacientes. Está hecho con Laravel, Vue e Inertia, y la interfaz está en español de México. Es de
marca blanca: el nombre, el domicilio, el membrete y el logotipo de cada hospital son datos y configuración, no código.

El nombre «Exclie Hospital» es provisional y vive en un solo lugar: `config/brand.php` (o la variable
`BRAND_PRODUCT`). Es una variante del HIS de corta estancia de la misma familia, ampliada con los módulos de un
hospital general (ver «Qué trae»).

> **Aviso clínico.** Exclie Hospital es una herramienta de apoyo administrativo y documental. No sustituye el juicio
> del personal de salud. Los textos de ejemplo que trae (consentimientos informados, aviso de privacidad, términos,
> liberación de responsabilidad) no sirven tal cual: cada hospital los sustituye por los suyos, revisados por su
> asesor legal y su cuerpo médico. Quien instale el sistema responde de su validación, de su configuración y del
> cumplimiento de la normativa que le aplique (expediente clínico, protección de datos personales, firma electrónica,
> conservación de mensajes de datos, regulación sanitaria y fiscal). Este repositorio no afirma ninguna certificación.

## Qué trae

- **Admisión y agenda:** alta de pacientes con CURP y búsqueda en el padrón, lista de trabajo, AgendaQX
  (programación de cirugías por quirófano, con tiempos y equipo quirúrgico) y agendas de consultorio.
- **Urgencias:** registro de llegadas y tablero de triage de cinco niveles con su hoja impresa.
- **Hospitalización:** camas y sillones por área (terapia intensiva, intermedia, hemodiálisis, quimioterapia,
  urgencias, maternidad), kárdex, registros e indicaciones de enfermería y nota de egreso.
- **Consulta externa:** consultorios, tipos de cita y citas con su ciclo (programada, confirmada, en espera, llegó,
  en consulta, atendida), con la agenda del día impresa.
- **Laboratorio:** catálogo de analitos con rangos de referencia por edad y sexo, captura de resultados con bandera
  de fuera de rango y su impreso.
- **Banco de sangre:** inventario de unidades por grupo y componente, y solicitudes de transfusión.
- **Dietas:** catálogo de dietas hospitalarias, órdenes por cama y las hojas para cocina.
- **Interconsultas:** solicitud entre servicios, bandeja por especialidad y respuesta con nota.
- **Procedimiento quirúrgico:** hoja de ingreso, consentimientos informados versionados, lista de cirugía segura,
  anestesia (pre, trans y recuperación), notas quirúrgicas, de ingreso, preoperatoria, de evolución y de egreso,
  recetas (incluidos controlados), histopatología, implantes, fotografía clínica y diagnóstico con su PDF. Las notas
  finalizadas se sellan y no se editan: corregir crea una versión nueva.
- **Documentos firmados con e.firma (opcional):** el médico da de alta su e.firma del SAT; la llave se guarda cifrada
  y se desbloquea por jornada. Recetas, notas de egreso, solicitudes de laboratorio, consentimientos y constancias
  salen con folio y QR a una página pública de verificación que no muestra datos del paciente. El estado del
  certificado se revisa en el OCSP del SAT. La constancia de conservación NOM-151 queda apagada hasta contratar un
  prestador de servicios de certificación (ver «Firma electrónica»). Trae un modo de demostración con certificados
  ficticios.
- **Impresos:** cada hoja sale sobre el membrete del hospital con folio y QR de verificación.
- **Inventario y farmacia:** catálogo de insumos y medicamentos, almacenes (incluida la farmacia intrahospitalaria),
  lotes y caducidades, entradas, traspasos, órdenes de compra, proveedores y convenios, charolas quirúrgicas,
  consumo por procedimiento y libro de controlados.
- **Cobro:** cotizaciones, cuenta del paciente en paquete o desglosada, punto de venta con IVA calculado en el
  servidor, corte de caja, tarjetas de cliente frecuente y facturación CFDI 4.0 por Facturapi (opcional).
- **Personal:** médicos credencializados con su registro público de solicitudes, personal con guardias que cruzan la
  medianoche, checador por PIN y bitácoras por área con firma.
- **Portal del paciente:** cuenta propia del paciente y resultados por enlace opaco con vencimiento y segundo factor.
- **Administración:** perfiles de acceso por puesto con matriz de permisos y pestañas por rol, reportes, finanzas,
  documentos legales versionados, derechos ARCO, exportación SINBA GIIS-B002 y manuales de uso por puesto.
- **Seguridad:** permisos por rol y por perfil, alcance por unidad, bitácora de solo agregar que sobrevive al borrado
  de un paciente, sellos de integridad de los documentos clínicos (`php artisan seals:verify`), límite de intentos de
  inicio de sesión, cabeceras de seguridad y política de contenido (CSP).

## Requisitos

- macOS o Linux. Las pruebas de este repositorio se corren en macOS con herramientas nativas (Homebrew).
- PHP 8.4 o posterior (se desarrolla con 8.5) con las extensiones `ctype`, `dom`, `fileinfo`, `gd`, `iconv`,
  `mbstring`, `openssl`, `pdo_sqlite`, `sodium`, `tokenizer`, `xml` y `zip`; `pdo_mysql` para MySQL.
- Composer 2.
- Node.js 20.19 o 22.12 en adelante, y npm.
- SQLite para desarrollo; MySQL 8 para un servidor.
- La línea de comandos `openssl` (la usa la consulta OCSP de la e.firma).
- Opcionales: Python 3 con `pypdf` y `reportlab` (llenar formatos de aseguradoras), Chrome o Chromium (generar el PDF
  de los manuales), Meilisearch (búsqueda), una llave de Gemini (funciones de IA), una cuenta de Facturapi (CFDI), una
  de Stripe (recarga de créditos de IA con tarjeta) y un servicio de manejo de llaves para custodiar la e.firma en un
  servidor (ver «Firma electrónica»).

## Instalación desde cero con datos de demostración

Todo lo que siembra la demostración es ficticio: el hospital, su domicilio, pacientes, personal, médicos,
departamentos, precios y certificados de firma.

```bash
git clone <url-del-repositorio> exclie-hospital
cd exclie-hospital
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed      # esquema y base de demostración
npm ci
npm run build                   # o `npm run dev` mientras se programa
php artisan serve               # http://127.0.0.1:8000
```

La siembra avisa que no encontró los catálogos CIE-10 y CIE-11 y sigue: ver «Catálogos de diagnósticos».

### Cuentas de demostración

`database/seeders/DemoUsersSeeder.php` crea una cuenta por puesto (`admin@his.test`, `medico@his.test`,
`recepcion@his.test`, `admin.caja@his.test`, `enfermeria@his.test`, `quirofano@his.test`, `almacen@his.test`,
`tecnico@his.test` y `captura@his.test`), todas con una contraseña aleatoria que nadie conoce. Se entra con los
**accesos rápidos** del login (un botón por puesto, sin contraseña), que vienen cerrados: solo para una demostración
en un equipo local se encienden con `LOGIN_QUICK_ACCESS=true` en el `.env`. En un servidor alcanzable dejarían entrar
a cualquiera como Administrador.

Antes de cargar datos reales, el administrador declara la base con datos reales en Configuración: desde ese momento
las cuentas de demostración dejan de entrar, los accesos rápidos se cierran solos y los seeders ya no siembran
personas ni datos de ejemplo. `php artisan demo:rotar-contrasenas` y `php artisan his:purgar-datos-de-prueba`
(ambas en modo ensayo si no se les pasa `--ejecutar`) ayudan a limpiar una base que se usó para probar.

### Servidor sin datos de demostración

En un servidor no se corre `migrate --seed`. La base se crea y se mantiene con:

```bash
php artisan migrate --force
php artisan db:seed --class=ProductionBaseSeeder --force     # idempotente: se repite en cada despliegue
php artisan db:seed --class=MedicalCatalogsSeeder --force    # cuando ya estén los CSV de la CIE
```

`ProductionBaseSeeder` siembra la unidad, una identidad de ejemplo (se cambia en Configuración → Datos de la
empresa), los catálogos de infraestructura, las cuentas por puesto con contraseña aleatoria y un paciente de prueba;
no siembra pacientes, cobros ni documentos de demostración. La primera cuenta propia de administración se crea en la
consola y después recibe su perfil de acceso:

```bash
php artisan tinker --execute="App\Models\User::forceCreate(['name' => 'Administración', 'email' => 'admin@tu-hospital.mx', 'password' => Illuminate\Support\Facades\Hash::make('una-contraseña-larga'), 'role' => App\Enums\UserRole::ADMIN, 'active' => true, 'branch_id' => App\Models\Branch::query()->value('id')]);"
php artisan db:seed --class=AccessProfileSeeder --force
```

### Pruebas

```bash
npm run build                                                      # primero: algunas pruebas leen el manifiesto de Vite
php -d opcache.enable_cli=0 -d memory_limit=1G vendor/bin/phpunit --no-progress
```

La suite corre en SQLite en memoria y no toca `database/database.sqlite`. Se apaga opcache en la línea de comandos
porque el JIT de algunas instalaciones de PHP provoca fallas falsas.

`tests/Feature/NoClientTracesTest.php` revisa que no se cuele el nombre de un cliente o de una persona en el
repositorio. Guarda huellas SHA-256, no los nombres; para agregar uno, `php tools/rastros/huella.php completo "Nombre"`.

### Tareas programadas

`php artisan schedule:run` cada minuto (cron o equivalente) corre la verificación nocturna de los sellos de los
documentos clínicos (`seals:verify`), la revisión diaria de las e.firma en custodia contra el OCSP del SAT
(`signing:recheck`), los reintentos de la constancia NOM-151 cuando hay prestador configurado
(`signing:nom151-stamp`) y la limpieza de las visitas registradas a una demostración (`demo-visits:prune`).

## Configurar el hospital

- **Nombre, domicilio, teléfono, licencia sanitaria y RFC:** Configuración → Datos de la empresa. Los toman todos
  los impresos, los correos, la pestaña del navegador y el portal (`App\Support\ClinicIdentity`). La identidad
  fiscal (emisor del CFDI) se captura en Config. Facturación.
- **Módulos:** Configuración → Módulos del sistema enciende o apaga el quirófano, el expediente quirúrgico, el
  inventario avanzado, la e.firma, el personal y el Residente de IA. Urgencias, banco de sangre, dietas, consulta
  externa e interconsultas se abren por perfil de acceso (Configuración → Usuarios y permisos).
- **Imágenes de la marca:** variables del `.env`, rutas relativas a `public/` (`config/brand.php`). Sin imágenes, el
  sistema escribe el nombre del hospital.

| Variable | Qué cambia |
|---|---|
| `BRAND_PRODUCT` | Nombre del producto (por omisión «Exclie Hospital», escrito solo en `config/brand.php`) |
| `APP_NAME` | Título de la pestaña y remitente de correo mientras no haya nombre capturado; vacío = el del producto |
| `BRAND_LOGO` | Logotipo para fondo claro (login, portal) |
| `BRAND_LOGO_DARK` | Logotipo en blanco para el panel del login, la franja de los impresos y las páginas públicas |
| `BRAND_SYMBOL` | Símbolo cuadrado: menú lateral, favicon y pie de los impresos |
| `BRAND_PATTERN` | Patrón de fondo del panel de bienvenida del login |
| `BRAND_TAGLINE` | Línea corta bajo el nombre en el menú lateral |
| `DEMO_HIDE_BRANDING` | `true` oculta nombre y logotipo del hospital (demostraciones) |

- **Textos legales y consentimientos:** Doc. Legales. Cada cambio publica una versión nueva y los documentos ya
  entregados conservan la suya.
- **Formatos de aseguradoras:** el repositorio no trae ninguno (son documentos de terceros). Cada hospital pone en
  `resources/insurance-templates/` (o en la carpeta de `INSURANCE_TEMPLATES_PATH`) el PDF en blanco de cada
  aseguradora como `<CLAVE>.pdf` y su mapa de campos como `<CLAVE>_fields.json`: una lista de campos si el PDF trae
  formulario, o un objeto con la página y la posición de cada campo para escribir encima. Hay dos ejemplos ficticios
  en `tests/fixtures/insurance-templates/`.
- **Manuales:** `resources/manuales/` trae el texto de un manual por puesto y de un manual general, sin capturas de
  pantalla. Cada hospital agrega las suyas y genera el PDF con `resources/manuales/generar-manual.py`
  (instrucciones en su `README.md`; colores y logotipos en `resources/manuales/marca.json`).

## Firma electrónica (e.firma) y NOM-151

- El módulo se enciende en Configuración → Módulos del sistema. Cada médico da de alta su certificado y su llave de
  e.firma del SAT; el sistema exige que los haya emitido una de las autoridades certificadoras del SAT que vienen en
  `resources/certs/sat/` y consulta su estado en el OCSP del SAT.
- La llave del médico se guarda cifrada. En desarrollo y pruebas la llave maestra se deriva de `APP_KEY`
  (`SIGNING_CUSTODIAN=local`); con `APP_ENV=production` el valor por omisión es `kms`, que usa Google Cloud KMS
  (`SIGNING_KMS_KEY`). Quien instale en otro proveedor debe escribir su propio custodio
  (`App\Domain\Signing\Contracts\KeyCustodian`) antes de usar firmas reales.
- **NOM-151:** apagada por omisión (`NOM151_DRIVER=none`). Con un prestador de servicios de certificación contratado se
  usa `NOM151_DRIVER=rfc3161` y su URL y credenciales. `NOM151_DRIVER=demo` con `php artisan signing:nom151-demo-tsa`
  crea una autoridad de sellado propia, rotulada como demostración, que no tiene valor legal.
- El botón de demostración de la pantalla de e.firma crea un certificado ficticio para probar el flujo; los
  documentos que firma quedan marcados como demostración.

## Catálogos de diagnósticos

- **CIE-11:** no viene en el repositorio. Es de la Organización Mundial de la Salud, con licencia CC BY-ND 3.0 IGO.
  Cada instalación la descarga de la OMS (<https://icd.who.int>, archivo «SimpleTabulation-ICD-11-MMS-es»), la
  convierte a un CSV de dos columnas (código y título, UTF-8) y la deja en `database/data/cie11.csv`, que git ignora;
  después corre `php artisan db:seed --class=MedicalCatalogsSeeder`. El archivo de la OMS es texto separado por
  tabuladores, con encabezados; esta conversión toma las columnas `Code` y `Title`, quita los guiones que marcan el
  nivel en el título y deja fuera las agrupaciones sin código:

  ```bash
  python3 - SimpleTabulation-ICD-11-MMS-es.txt database/data/cie11.csv <<'EOF'
  import csv, re, sys
  with open(sys.argv[1], encoding='utf-8-sig', newline='') as src, \
       open(sys.argv[2], 'w', encoding='utf-8', newline='') as dst:
      out = csv.writer(dst)
      out.writerow(['codigo', 'descripcion'])
      for row in csv.DictReader(src, delimiter='\t'):
          if row['Code'] and row['Title']:
              out.writerow([row['Code'], re.sub(r'^(- )+', '', row['Title']).strip()])
  EOF
  ```

- **CIE-10:** no viene en el repositorio. Cada instalación obtiene su copia de la fuente oficial de su autoridad
  sanitaria o de la OMS/OPS, según su licencia, la deja en `database/data/cie10.csv` (código y descripción, UTF-8) y
  corre el mismo seeder.
- Sin catálogos, el sistema funciona con los diagnósticos que cada médico captura.

## Funciones de inteligencia artificial de apoyo

Son **apoyo, no diagnóstico**: proponen borradores que una persona revisa, corrige y firma. No son un dispositivo
médico ni están certificadas como tal; cada instalación decide si las usa y responde de su uso. Ninguna se activa sin
la llave del proveedor en el `.env` (cada instalación usa la suya) y todas cobran de un monedero de créditos por
instalación que el administrador recarga (Créditos IA). Envían al proveedor los datos que cada función necesita,
incluidos datos de salud: antes de encenderlas, revisa el aviso de privacidad y los términos del proveedor.

| Función | Qué hace |
|---|---|
| Captura por foto de identificación | Lee una identificación y propone los datos del paciente; admisión los confirma |
| Dictado de notas y formularios | Transcribe lo que dicta el médico y lo reparte en los campos del formulario |
| Informe de aseguradora | Propone el llenado del formato de la aseguradora a partir del dictado y del expediente |
| Residente | Resume el historial del paciente para el equipo médico; no diagnostica ni firma |

El código está en `app/Domain/Ai/`. El proveedor por omisión es Gemini; la estructura del dictado puede usar Claude
por Vertex AI o por la API de Anthropic (`config/services.php`).

## Seguridad

- Un servidor debe correr con `APP_ENV=production`, `APP_DEBUG=false` y `LOGIN_QUICK_ACCESS=false`.
- Las llaves y contraseñas van solo en `.env`, que no se versiona.
- Si encuentras una vulnerabilidad, no abras un reporte público: usa el reporte privado de vulnerabilidades del
  repositorio o escribe al titular para coordinar la corrección. No uses datos reales de pacientes en reportes ni
  pruebas.

## Licencia

Copyright (C) 2026 Gustavo Alberto Morales Fierro

Este programa es software libre: puedes redistribuirlo y modificarlo bajo los términos de la Licencia Pública General
Affero de GNU, versión 3, publicada por la Free Software Foundation. El texto completo está en `LICENSE`. Si ofreces
el sistema a usuarios a través de una red, la licencia te obliga a ofrecerles también el código fuente de tu versión.

Para usarlo en condiciones distintas a las de la AGPL-3.0 existe una licencia comercial aparte; pídela al titular.

El código y los datos de terceros que vienen en el repositorio conservan su propia licencia: ver
`THIRD-PARTY-NOTICES.md`. La lista de dependencias está en `sbom/exclie-hospital.cdx.json`.

---

## English summary

Exclie Hospital is a hospital information system for general hospitals, built with Laravel, Vue and Inertia. It
covers admission, emergency triage, inpatient beds, operating-room scheduling, outpatient clinics, laboratory results
with reference ranges, blood bank, diets, inter-service consultations, the clinical record (consents, anesthesia,
surgical, nursing and discharge notes, prescriptions), inventory and pharmacy, billing with server-side tax
calculation and Mexican e-invoicing (CFDI), documents signed with the physician's SAT e.firma with a public
verification QR, and a patient portal. It is white-label: each hospital's name, letterhead and logo are data and
configuration. The user interface is in Mexican Spanish. The product name is provisional and lives only in
`config/brand.php`.

**Clinical notice.** Exclie Hospital is a support tool. Its sample legal texts and consent templates must be replaced
by each hospital's own, reviewed by its lawyers and medical staff. The optional AI features (ID capture, dictation,
insurer forms, a record-summary assistant) produce drafts that staff review and sign; they are not a diagnosis and
are not a certified medical device. Each installation is responsible for their use. This repository claims no
certification.

**Quick start:** `composer install`, `cp .env.example .env`, `php artisan key:generate`,
`touch database/database.sqlite`, `php artisan migrate --seed`, `npm ci`, `npm run build`, `php artisan serve`. All
seeded data is fictitious; demo accounts have random passwords and are reached through the quick-access buttons,
enabled only with `LOGIN_QUICK_ACCESS=true` on a local machine. ICD-10 and ICD-11 catalogs are not included (see
«Catálogos de diagnósticos»). Run production servers with `APP_ENV=production`, `APP_DEBUG=false` and
`LOGIN_QUICK_ACCESS=false`.

**License.** Licensed under the GNU Affero General Public License, version 3 only (`LICENSE`). A separate commercial
license is available from the copyright holder. Third-party components keep their own licenses
(`THIRD-PARTY-NOTICES.md`).

Copyright (C) 2026 Gustavo Alberto Morales Fierro
