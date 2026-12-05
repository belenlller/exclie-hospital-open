#!/usr/bin/env python3
"""
Genera el PDF descargable de cada manual de la zona «Entrenamiento».

MÉTODO DE LA CASA — no se inventa otra cadena de generación. Es el mismo
generador que ya se probó en otro sistema de la familia: capturas en base64 →
HTML autocontenido → PDF por Chrome headless, y SOLO biblioteca estándar. Lo que
cambia respecto de aquel es de dónde sale el texto:

  · Aquel leía UN `secciones.json` plano (un manual único, general).
  · Aquí lee el `manual.json` de CADA carpeta de `resources/manuales/`, porque el
    plan del 29-ago pide cuadernillos POR PERFIL, no un manual único.

Se conservan tal cual las dos decisiones que hacían útil al original:
  1. Las imágenes van EMBEBIDAS en base64 — el PDF no depende de rutas ni de que
     las capturas sigan existiendo donde estaban.
  2. El PDF se genera AQUÍ y se COMMITEA. No se produce en cada descarga: eso
     obligaría a llevar Chrome dentro del contenedor de producción para servir un
     archivo que solo cambia cuando cambia el manual.

Uso:
    python3 resources/manuales/generar-manual.py            # todos los manuales
    python3 resources/manuales/generar-manual.py <slug> …   # solo esos
    … --marca=<ruta/marca.json>                              # otra identidad visual
    … --sin-marca                                            # versión neutra (white label sin logos)

Sale: resources/manuales/<slug>/MANUAL-<slug>.pdf

MARCA (white label). Los colores, la tipografía y los logos de la portada y los encabezados salen de
`resources/manuales/marca.json` (o de `--marca=`), nunca del código: en otra instalación se cambia ese
archivo. El nombre de la institución NO se escribe ahí — lo dice su logo —, así el árbol sigue sin texto de
marca (guardia M-009, InstitutionBrandingTest). Sin marca.json, o con `--sin-marca`, sale la versión neutra.

Campos opcionales de un capítulo que este generador entiende además de los básicos:
  · `tabla`:   {"columnas": [...], "filas": [[...], ...]}
  · `enlaces`: [{"titulo", "url", "qr", "nota"}] → tarjeta con el QR (PNG en capturas/, ver generar-qr.php)
               y la dirección clicable. Las URL en descripciones y pasos también salen como enlace.
Y del manual: `"compacto": true` encadena los capítulos sin salto de página (cuadernillos cortos).
"""

import base64
import os
import re
import html
import json
import pathlib
import shutil
import subprocess
import sys

BASE = pathlib.Path(__file__).parent

# Extensiones admitidas para las capturas. El SVG está en la lista porque las
# capturas de EJEMPLO son maquetas vectoriales (diffeables en el repo); las reales
# del recorrido serán .png o .jpg.
MIME = {
    '.png': 'image/png',
    '.jpg': 'image/jpeg',
    '.jpeg': 'image/jpeg',
    '.webp': 'image/webp',
    '.svg': 'image/svg+xml',
}

# Chrome headless: se prueban los nombres habituales y se usa el primero que exista.
CHROMES = ['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser',
           '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome']


def buscar_chrome():
    return next((c for c in CHROMES if shutil.which(c) or pathlib.Path(c).exists()), None)


def e(texto) -> str:
    """Escapa a HTML. El manual lo escribe una persona, no un programa: si alguien
    pega un `<` en un paso, el PDF no debe romperse ni ejecutar nada."""
    return html.escape(str(texto or ''))


NEUTRA = {
    'primario': '#0F766E', 'primario_oscuro': '#134E4A', 'acento': '#99F6E4', 'texto': '#3C414B',
    'texto_suave': '#5B6472', 'fondo_suave': '#F0FDFA',
}


def cargar_marca(argumentos: list) -> dict:
    """Identidad visual: --sin-marca → neutra; --marca=<ruta> o resources/manuales/marca.json si existe."""
    if '--sin-marca' in argumentos:
        return dict(NEUTRA)
    ruta = next((a.split('=', 1)[1] for a in argumentos if a.startswith('--marca=')), None)
    ruta = pathlib.Path(ruta) if ruta else BASE / 'marca.json'
    if not ruta.exists():
        return dict(NEUTRA)
    datos = json.loads(ruta.read_text(encoding='utf-8'))
    marca = dict(NEUTRA)
    marca.update({k: v for k, v in datos.items() if not k.startswith('_')})

    def archivo64(relativa, mime):
        p = (ruta.parent / relativa).resolve() if relativa else None
        return f'data:{mime};base64,' + base64.b64encode(p.read_bytes()).decode() if p and p.exists() else ''

    for clave in ('logo_blanco', 'logo_color', 'simbolo'):
        marca[clave] = archivo64(marca.get(clave), 'image/png')
    tipo = marca.get('tipografia') or {}
    marca['fuentes_css'] = ''.join(
        f"@font-face {{ font-family: '{tipo.get('familia')}'; font-weight: {peso}; src: url({archivo64(rel, 'font/woff2')}) format('woff2'); }}\n"
        for peso, rel in (tipo.get('archivos') or {}).items() if archivo64(rel, 'font/woff2')
    )
    marca['familia'] = tipo.get('familia') if marca['fuentes_css'] else ''
    return marca


URL = re.compile(r'(https?://[^\s<>()«»"]+[^\s<>()«»".,;:])')


def t(texto) -> str:
    """Texto escapado con las direcciones http(s) convertidas en enlaces (clicables en el PDF)."""
    return URL.sub(lambda m: f'<a href="{m.group(1)}">{m.group(1)}</a>', e(texto))


def img64(carpeta: pathlib.Path, nombre: str) -> str:
    if not nombre:
        return ''
    ruta = carpeta / 'capturas' / nombre
    if not ruta.exists():
        return ''
    mime = MIME.get(ruta.suffix.lower())
    if not mime:
        return ''
    return f'data:{mime};base64,' + base64.b64encode(ruta.read_bytes()).decode()


def bloque_capitulo(carpeta: pathlib.Path, i: int, cap: dict) -> str:
    pasos = ''.join(f'<li>{t(p)}</li>' for p in cap.get('pasos', []))
    fallos = ''.join(
        f'<li><b>{e(f.get("problema"))}</b><br>{t(f.get("solucion"))}</li>'
        for f in cap.get('si_algo_sale_mal', [])
    )
    img = img64(carpeta, cap.get('captura', ''))
    if img:
        pie = f'<p class="pie">{t(cap.get("captura_pie"))}</p>' if cap.get('captura_pie') else ''
        imagen = f'<img class="captura" src="{img}" alt="{e(cap.get("titulo"))}">{pie}'
    elif cap.get('captura'):
        imagen = '<p class="sin">[captura pendiente del recorrido]</p>'
    else:
        imagen = ''

    tabla = ''
    if (cap.get('tabla') or {}).get('columnas'):
        cab = ''.join(f'<th>{e(c)}</th>' for c in cap['tabla']['columnas'])
        filas = ''.join('<tr>' + ''.join(f'<td>{t(c)}</td>' for c in fila) + '</tr>' for fila in cap['tabla'].get('filas', []))
        tabla = f'<table class="tabla"><thead><tr>{cab}</tr></thead><tbody>{filas}</tbody></table>'

    enlaces = ''
    for enl in cap.get('enlaces', []):
        qr = img64(carpeta, enl.get('qr', ''))
        enlaces += f'''<div class="enlace">
          {f'<img class="qr" src="{qr}" alt="QR {e(enl.get("titulo"))}">' if qr else ''}
          <div><b>{e(enl.get('titulo'))}</b><br><a href="{e(enl.get('url'))}">{e(enl.get('url'))}</a>
          {f'<p class="nota">{t(enl.get("nota"))}</p>' if enl.get('nota') else ''}</div></div>'''
    if enlaces:
        enlaces = f'<div class="enlaces">{enlaces}</div>'

    return f'''
    <section id="{e(cap.get('id') or f'cap-{i:02d}')}">
      <h2><span class="num">{i}</span>{e(cap.get('titulo'))}</h2>
      {f'<p class="ruta">Dónde: <code>{e(cap["ruta"])}</code></p>' if cap.get('ruta') else ''}
      {f'<p>{t(cap["descripcion"])}</p>' if cap.get('descripcion') else ''}
      {f'<ol class="pasos">{pasos}</ol>' if pasos else ''}
      {tabla}
      {enlaces}
      {imagen}
      {f'<div class="mal"><h3>Si algo sale mal</h3><ul>{fallos}</ul></div>' if fallos else ''}
    </section>'''


def generar(carpeta: pathlib.Path, marca: dict) -> pathlib.Path:
    datos = json.loads((carpeta / 'manual.json').read_text(encoding='utf-8'))
    slug = datos['slug']
    capitulos = datos.get('capitulos', [])
    compacto = bool(datos.get('compacto'))
    m = marca

    indice = ''.join(
        f'<li><a href="#{e(c.get("id") or f"cap-{i:02d}")}">{e(c.get("titulo"))}</a></li>'
        for i, c in enumerate(capitulos, 1)
    )
    cuerpo = ''.join(bloque_capitulo(carpeta, i, c) for i, c in enumerate(capitulos, 1))

    flujo = datos.get('flujo') or {}
    bloque_flujo = ''
    if flujo.get('recibe_de') or flujo.get('entrega_a'):
        bloque_flujo = f'''<div class="flujo"><h3>Su lugar en el flujo</h3>
        <p><b>Recibe de:</b> {e(flujo.get('recibe_de'))}</p>
        <p><b>Entrega a:</b> {e(flujo.get('entrega_a'))}</p></div>'''

    aviso_ejemplo = (
        '<p class="aviso">⚠ Este cuadernillo está marcado como <b>EJEMPLO / BORRADOR</b>: '
        'su contenido definitivo lo produce el recorrido con capturas del sistema.</p>'
        if datos.get('ejemplo') else ''
    )
    logo_portada = f'<img class="logo" src="{m["logo_blanco"]}" alt="">' if m.get('logo_blanco') else ''
    simbolo = f'<img class="simbolo" src="{m["simbolo"]}" alt="">' if m.get('simbolo') else ''
    familia = f"'{m['familia']}', " if m.get('familia') else ''
    tipo_doc = datos.get('tipo_documento') or ('Guía' if compacto else 'Manual de operación')
    qr = datos.get('portada_qr') or {}
    qr_img = img64(carpeta, qr.get('imagen', '')) if qr else ''
    qr_portada = (f'<div class="qr-portada"><img src="{qr_img}" alt="QR"><p><b>{e(qr.get("texto"))}</b><br>'
                  f'<a href="{e(qr.get("url"))}">{e(qr.get("url"))}</a></p></div>') if qr_img else ''
    meta = datos.get('portada_meta') or 'Capturas tomadas con pacientes de demostración: son ficticios, igual que los precios.'

    doc = f'''<!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8"><title>{e(datos.get('titulo'))}</title>
<style>
  {m.get('fuentes_css', '')}
  @page {{ size: letter; margin: 16mm 14mm; }}
  * {{ box-sizing: border-box; margin: 0; padding: 0; }}
  body {{ font-family: {familia}'Helvetica Neue', Arial, sans-serif; color: {m['texto']}; font-size: 11px; line-height: 1.5; }}
  a {{ color: {m['primario']}; }}
  .portada {{ height: 247mm; display: flex; flex-direction: column; page-break-after: always; border-radius: 6px; overflow: hidden; border: 1px solid {m['fondo_suave']}; }}
  .portada .banda {{ background: {m['primario']}; border-bottom: 5px solid {m['acento']}; padding: 16mm 14mm 12mm; color: #fff; }}
  .portada .banda .logo {{ height: 30mm; width: auto; display: block; margin-bottom: 10mm; }}
  .portada .banda .sub {{ color: #dbe6ff; text-transform: uppercase; letter-spacing: 3px; font-size: 11px; font-weight: 600; }}
  .portada .banda h1 {{ font-size: 30px; line-height: 1.15; margin: 4px 0 6px; font-weight: 800; }}
  .portada .banda .subtitulo {{ font-size: 13px; color: #fff; opacity: .92; }}
  .portada .banda a {{ color: #fff; }}
  .portada .qr-portada {{ display: flex; align-items: center; gap: 6mm; margin-top: 8mm; }}
  .portada .qr-portada img {{ width: 38mm; height: 38mm; border: 1px solid {m['fondo_suave']}; border-radius: 4px; }}
  .portada .qr-portada p {{ font-size: 12px; color: {m['texto']}; }}
  .portada .cuerpo {{ flex: 1; padding: 12mm 14mm; display: flex; flex-direction: column; justify-content: space-between; background: #fff; }}
  .portada .resumen {{ font-size: 12.5px; color: {m['texto']}; max-width: 150mm; }}
  .portada .meta {{ color: {m['texto_suave']}; font-size: 10px; border-top: 2px solid {m['acento']}; padding-top: 6px; display: flex; justify-content: space-between; align-items: flex-end; gap: 10mm; }}
  .portada .simbolo {{ height: 12mm; width: auto; }}
  .indice {{ {'' if compacto else 'page-break-after: always;'} margin-bottom: 8mm; }}
  .indice h2 {{ margin-bottom: 8px; }}
  .indice ol {{ padding-left: 18px; }}
  .indice li {{ margin-bottom: 3px; }}
  .indice a {{ color: {m['texto']}; text-decoration: none; }}
  section {{ {'margin-top: 7mm;' if compacto else 'page-break-before: always;'} }}
  h2 {{ font-size: 15px; color: {m['primario_oscuro']}; border-bottom: 2px solid {m['primario']}; padding-bottom: 4px; margin-bottom: 6px; display: flex; align-items: center; gap: 8px; page-break-after: avoid; }}
  h2 .num {{ background: {m['primario']}; color: #fff; border-radius: 5px; font-size: 11px; min-width: 22px; height: 22px; display: inline-flex; align-items: center; justify-content: center; padding: 0 6px; }}
  h3 {{ font-size: 12px; margin-bottom: 4px; color: {m['primario_oscuro']}; }}
  .ruta {{ color: {m['texto_suave']}; font-size: 10px; margin-bottom: 6px; page-break-after: avoid; }}
  code {{ background: {m['fondo_suave']}; padding: 1px 5px; border-radius: 3px; font-size: 10px; }}
  .pasos {{ margin: 8px 0 8px 20px; }}
  .pasos li {{ margin-bottom: 3px; }}
  img.captura {{ width: 100%; margin-top: 10px; border: 1px solid #d6dbe1; border-radius: 4px; }}
  {'img.captura { width: auto; max-width: 100%; max-height: 78mm; display: block; margin: 8px auto 0; page-break-inside: avoid; }' if compacto else ''}
  .pie {{ color: {m['texto_suave']}; font-size: 10px; margin-top: 4px; font-style: italic; }}
  .sin {{ color: #b42318; font-style: italic; }}
  .tabla {{ width: 100%; border-collapse: collapse; margin: 8px 0; font-size: 10.5px; page-break-inside: avoid; }}
  .tabla th {{ background: {m['primario']}; color: #fff; text-align: left; padding: 5px 7px; font-weight: 600; }}
  .tabla td {{ border-bottom: 1px solid {m['fondo_suave']}; padding: 5px 7px; vertical-align: top; }}
  .tabla tr:nth-child(even) td {{ background: {m['fondo_suave']}; }}
  .tabla td:first-child {{ font-weight: 600; white-space: nowrap; }}
  .enlaces {{ display: grid; grid-template-columns: 1fr 1fr; gap: 8px; margin: 8px 0; }}
  .enlace {{ display: flex; gap: 8px; align-items: center; border: 1px solid #d6dbe1; border-left: 4px solid {m['primario']}; border-radius: 5px; padding: 6px; page-break-inside: avoid; }}
  .enlace img.qr {{ width: 34mm; height: 34mm; flex-shrink: 0; }}
  .enlace a {{ font-size: 9px; word-break: break-all; }}
  .enlace .nota {{ font-size: 9.5px; color: {m['texto_suave']}; margin-top: 3px; }}
  .aviso {{ background: #fffbeb; border: 1px solid #fde68a; padding: 8px 10px; border-radius: 4px; margin-top: 14px; font-size: 10px; }}
  .flujo {{ background: {m['fondo_suave']}; border: 1px solid {m['acento']}; padding: 8px 10px; border-radius: 4px; margin-top: 14px; }}
  .flujo p {{ margin-top: 3px; }}
  .mal {{ background: #fff7ed; border: 1px solid #fed7aa; padding: 8px 10px; border-radius: 4px; margin-top: 12px; page-break-inside: avoid; }}
  .mal ul {{ margin-left: 16px; }}
  .mal li {{ margin-bottom: 4px; }}
</style></head><body>

<div class="portada">
  <div class="banda">
    {logo_portada}
    <p class="sub">{e(tipo_doc)}</p>
    <h1>{e(datos.get('titulo'))}</h1>
    <p class="subtitulo">{t(datos.get('subtitulo'))}</p>
  </div>
  <div class="cuerpo">
    <div><p class="resumen">{t(datos.get('resumen'))}</p>{qr_portada}</div>
    <div class="meta"><span>Versión del contenido: {e(datos.get('version'))}<br>{t(meta)}</span>{simbolo}</div>
  </div>
</div>

<div class="indice">
  <h2>{e(datos.get('titulo'))}</h2>
  {bloque_flujo}
  <h3 style="margin-top:10px">Contenido</h3>
  <ol>{indice}</ol>
  {aviso_ejemplo}
  {'' if compacto else '''<p class="aviso">Este manual es una guía de pantallas: qué es cada módulo y cómo se usa en el
  día a día. No sustituye la capacitación ni los procedimientos clínicos del hospital.</p>'''}
</div>

{cuerpo}

</body></html>'''

    html_path = carpeta / f'MANUAL-{slug}.html'
    pdf_path = carpeta / f'MANUAL-{slug}.pdf'
    html_path.write_text(doc, encoding='utf-8')

    chrome = buscar_chrome()
    if not chrome:
        print(f'  ! {slug}: no hay Chrome headless; queda el HTML en {html_path.name}')
        return html_path

    subprocess.run([
        chrome, '--headless', '--disable-gpu', '--no-sandbox',
        '--print-to-pdf=' + str(pdf_path),
        '--no-pdf-header-footer',
        str(html_path),
    ], check=True, capture_output=True)

    # El HTML es un intermedio: el artefacto que se commitea y se descarga es el PDF.
    html_path.unlink()
    print(f'  ✓ {slug}: {pdf_path.name} ({pdf_path.stat().st_size / 1024:.0f} KB, {len(capitulos)} capítulos)')
    return pdf_path


def main() -> int:
    argumentos = sys.argv[1:]
    pedidos = [a for a in argumentos if not a.startswith('--')]
    marca = cargar_marca(argumentos)
    carpetas = sorted(d for d in BASE.iterdir() if d.is_dir() and (d / 'manual.json').exists())
    if pedidos:
        carpetas = [d for d in carpetas if d.name in pedidos]
        faltantes = set(pedidos) - {d.name for d in carpetas}
        for f in faltantes:
            print(f'  ! no existe resources/manuales/{f}/manual.json')

    if not carpetas:
        print('No hay manuales que generar.')
        return 1

    for carpeta in carpetas:
        generar(carpeta, marca)
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
