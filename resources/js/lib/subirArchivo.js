// Sube UN archivo y avisa el avance (05-nov-2026).
//
// Con el tope en 1 GB por archivo, una subida puede tardar minutos; con `fetch` la pantalla solo
// decía «Subiendo…» y no se sabía si avanzaba. `fetch` no informa el avance de lo que se envía;
// XMLHttpRequest sí (`upload.onprogress`). Mismas cabeceras que antes: CSRF por la cookie
// XSRF-TOKEN, y Accept JSON para que un rechazo llegue como 422 con su mensaje y no como 302.
//
// Siempre resuelve, nunca rechaza: { ok, status, data }. status 0 = sin conexión o se cortó.
export function subirArchivo(url, formData, { onProgress } = {}) {
  return new Promise((resolve) => {
    const xhr = new XMLHttpRequest();
    xhr.open('POST', url);
    xhr.withCredentials = true;
    const xsrf = decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/) || [])[1] || '');
    xhr.setRequestHeader('X-XSRF-TOKEN', xsrf);
    xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
    xhr.setRequestHeader('Accept', 'application/json');
    if (onProgress) {
      xhr.upload.onprogress = (e) => {
        if (e.lengthComputable && e.total > 0) onProgress(Math.min(100, Math.round((e.loaded / e.total) * 100)));
      };
    }
    xhr.onload = () => {
      let data = {};
      try { data = JSON.parse(xhr.responseText || '{}'); } catch { /* sin cuerpo JSON */ }
      resolve({ ok: xhr.status >= 200 && xhr.status < 300, status: xhr.status, data });
    };
    xhr.onerror = () => resolve({ ok: false, status: 0, data: {} });
    xhr.onabort = () => resolve({ ok: false, status: 0, data: {} });
    xhr.send(formData);
  });
}

// El mensaje que se muestra cuando la subida no pasó.
export function mensajeDeRechazo({ status, data }, maxTexto) {
  if (status === 0) return 'Se cortó la conexión al subir. Vuelve a elegir el archivo.';
  if (status === 413) return `El archivo es demasiado grande para subirlo (máximo ${maxTexto}).`;
  if (status === 419) return 'La página caducó por estar abierta mucho tiempo. Recárgala y vuelve a subir los archivos.';
  if (status === 429) return 'Demasiados intentos seguidos; espera un momento.';
  return data?.errors?.file?.[0] || data?.message || 'No se pudo subir el archivo.';
}

// ¿Pasa del tope? Se revisa en el navegador para no gastar minutos subiendo algo que se va a rechazar.
export function excedeTope(file, maxMb) {
  return maxMb > 0 && file.size > maxMb * 1024 * 1024;
}
