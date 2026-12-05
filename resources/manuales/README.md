# Manuales del sistema — dónde viven y cómo se agregan

> **Esto es el CONTINENTE, no el contenido.** Aquí está definida la estructura que la zona
> «Entrenamiento» del sistema lee. El texto y las capturas de los manuales reales los produce el
> **recorrido con capturas**; quien lo haga solo tiene que depositar archivos siguiendo estas reglas.
>
> En este repositorio los manuales vienen **sin capturas ni PDF** (eran pantallas de una instalación): cada
> hospital toma las suyas, las declara en su `manual.json` y genera su PDF con `generar-manual.py`.

## Por qué el manual se versiona en el repo

Decisión de producto (2026-08-29), que a su vez sostiene esta regla: **el manual se actualiza con CADA cambio del sistema**.

Esa regla solo es verificable si el manual vive donde vive el código: si alguien cambia una pantalla
y no toca el manual, el diff lo enseña. Si el manual viviera en un Drive, en la base de datos o en un
bucket, la regla sería una buena intención — nadie podría probar que se rompió.

Consecuencia práctica: **una pantalla nueva y su capítulo de manual deberían entrar en el mismo
commit**, igual que ya pasa con «pantalla nueva + entrada de menú».

## Estructura de carpetas

```
resources/manuales/
├── README.md                     ← este archivo
├── generar-manual.py             ← generador de PDF (método de la casa; solo stdlib)
├── <slug-del-manual>/
│   ├── manual.json               ← metadatos + capítulos (LA fuente del texto)
│   ├── capturas/                 ← imágenes numeradas: 01-…, 02-…  El número da el orden
│   │   └── 01-loquesea.png
│   └── MANUAL-<slug>.pdf         ← generado por generar-manual.py; SE COMMITEA
└── …
```

* **Una carpeta por manual.** El nombre de la carpeta es el `slug` y es lo que aparece en la URL
  (`/entrenamiento/<slug>`), así que solo minúsculas, números y guiones.
* **Las capturas NO viven en `public/`.** Son fotos del sistema por dentro: se sirven por la ruta
  `/entrenamiento/<slug>/captura/<archivo>`, que exige sesión y aplica el mismo permiso que el
  manual. Además, el servidor solo entrega archivos que estén **declarados en `manual.json`** — un
  nombre inventado en la URL no baja nada.
* **El PDF se commitea ya generado.** No se produce en cada descarga: generarlo exige Chrome, y el
  contenedor de producción no tiene por qué llevarlo. Se genera aquí, se revisa, se commitea.

## `manual.json` — campos

| Campo | Obligatorio | Qué es |
|---|---|---|
| `slug` | sí | Debe coincidir con el nombre de la carpeta. |
| `titulo` | sí | Como se llama el cuadernillo. **Por PERFIL, no por persona** (plan §5.1): «Manual de Almacén», no «Manual de Rakel». |
| `subtitulo` | no | Línea de apoyo bajo el título. |
| `audiencia` | sí | `perfil` → lo ven los perfiles listados en `perfiles` (y el administrador). `todos` → lo ve **cualquier usuario autenticado**. |
| `perfiles` | si `audiencia=perfil` | Lista de **slugs** de `access_profiles` (`admision`, `almacen`, `enfermeria`, `enfermera-quirurgica`, `jefa-enfermeria`, `medico`, `admin`). |
| `resumen` | no | Un párrafo: de qué trata el cuadernillo. |
| `flujo` | no | `{ "recibe_de": "…", "entrega_a": "…" }` — el «su lugar en el flujo» del plan §2. |
| `version` | sí | Fecha `AAAA-MM-DD` de la última revisión del contenido. |
| `ejemplo` | no | `true` marca el manual como **borrador/ejemplo**; la pantalla lo rotula como tal. Quitarlo cuando el recorrido lo complete. |
| `capitulos` | sí | Lista ordenada. El orden del arreglo es el orden del manual. |

### Un capítulo

| Campo | Obligatorio | Qué es |
|---|---|---|
| `id` | sí | Ancla estable para enlazar desde el buscador (`cap-01`). No se renumera al insertar capítulos: se agrega uno nuevo. |
| `titulo` | sí | Nombre del capítulo. Es lo que el buscador devuelve para decir **en qué capítulo** está lo que encontró. |
| `ruta` | no | Cómo se llega en el sistema: `Menú → Lista de Trabajo`. |
| `descripcion` | no | Explicación en lenguaje llano. |
| `pasos` | no | Lista de pasos. Nivel de detalle acordado con el responsable del producto (plan §0.4): **«haga clic en el botón azul de arriba a la derecha»**, con la captura señalando ese botón. |
| `captura` | no | Nombre del archivo dentro de `capturas/`. Extensiones admitidas: `.png`, `.jpg`, `.jpeg`, `.webp`, `.svg`. |
| `captura_pie` | no | Pie de foto: qué hay que mirar en la imagen. |
| `si_algo_sale_mal` | no | Lista de `{ "problema": "…", "solucion": "…" }`. **Todo capítulo cierra con esta sección** (plan §0.8): los 2-3 errores típicos de esa pantalla y qué hacer. |

## Cómo agregar un manual (receta para el recorrido)

1. `mkdir resources/manuales/<slug>/capturas`
2. Copiar un `manual.json` existente y sustituir contenido. Empezar por `audiencia` y `perfiles`:
   si eso queda mal, la gente equivocada ve el cuadernillo equivocado.
3. Depositar las capturas numeradas en `capturas/`.
4. `python3 resources/manuales/generar-manual.py <slug>` (sin argumento: regenera todos).
5. `php artisan test --filter=TrainingManuals` — la suite valida la estructura de todos los
   manuales: si falta un campo o un capítulo apunta a una captura inexistente, falla ahí y no en
   producción.
6. Commitear `manual.json`, las capturas **y** el PDF generado.

## Reglas de acceso (las aplica el servidor, no la pantalla)

* La zona «Entrenamiento» se abre con la capacidad **`menu.entrenamiento`**. Quien no la tenga no ve
  la entrada del menú ni entra a la pantalla (404).
* Un manual con `audiencia: perfil` solo lo ven los perfiles listados **y el administrador**.
* Un manual con `audiencia: todos` lo ve **cualquier usuario autenticado**, tenga o no
  `menu.entrenamiento`. Hoy son tres: `checador-kiosco`, por decisión expresa del responsable del producto:
  el kiosco del checador lo usa todo el mundo, incluido el médico, *«es bueno para
  saber los movimientos de la clínica»*; `primeros-pasos` (entrar y leer la pantalla), y
  `manual-general`, el **manual general consolidado** del hospital: mapa de
  módulos, flujo del paciente de la admisión al egreso, un capítulo por módulo y el apartado de
  cumplimiento (NOM-004, impresos con folio y QR, e.firma, privacidad).
* El buscador solo busca dentro de lo que quien pregunta puede ver. No hay forma de descubrir el
  título de un manual ajeno por una coincidencia de texto.

## Marca de los PDF, tablas, enlaces y guías cortas (2026-10-20)

* **Marca (white label).** `generar-manual.py` toma colores, tipografía y logos de `resources/manuales/marca.json`
  (rutas relativas a ese archivo: logos en `public/img`, fuentes en `node_modules/@fontsource`). Otra instalación
  cambia ese archivo o usa `--marca=<ruta>`; `--sin-marca` genera la versión neutra. El **nombre** de la
  institución no se escribe en `marca.json` ni en ningún archivo de `resources/`: lo dice el logo, y así se
  respeta la guardia M-009 (`InstitutionBrandingTest`), que prohíbe texto de marca del cliente en el árbol.
* **Campos opcionales de un capítulo:** `tabla` (`{"columnas": […], "filas": [[…], …]}`) y `enlaces`
  (`[{"titulo", "url", "qr", "nota"}]`). Los PNG de los QR se generan y se **decodifican de vuelta** con
  `php resources/manuales/generar-qr.php <slug>`; quedan en `capturas/` y cuentan como capturas declaradas.
  Las direcciones `http(s)://` de descripciones y pasos salen como enlace (en el PDF y en la pantalla).
* **Del manual:** `"compacto": true` encadena capítulos sin salto de página (guías de 4–8 páginas),
  `"tipo_documento"` cambia el rótulo de la portada, `"portada_meta"` el texto al pie de la portada y
  `"portada_qr"` (`{"imagen", "url", "texto"}`) pone un QR en la portada.
