<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import {
  LayoutDashboard, Calendar, ClipboardList, FileText, Users, FolderCog,
  Wallet, BarChart3, Warehouse, Megaphone, FileCheck2,
  ChevronLeft, ChevronRight, LogOut, PanelLeft, Activity, ReceiptText, BadgeDollarSign, Network, Settings, Calculator, Scissors, CalendarDays, GraduationCap, FileSpreadsheet, ShieldCheck,
  Bell, MapPin, ChevronDown, Fingerprint, CreditCard, HeartPulse, Stethoscope, Truck, NotebookPen, KeyRound,
  BookLock, Handshake, TriangleAlert, Pin, Eye,
  // Módulos hospitalarios propios (Farmacia, Urgencias, Banco de Sangre, Dietas, Interconsultas).
  Pill, Siren, Droplets, Utensils, ArrowLeftRight } from 'lucide-vue-next';
import { cn } from '@/lib/utils';
import { limpiarBorradoresLocales } from '@/composables/useAutosave';
import { Button } from '@/Components/ui/button';

const page = usePage();
const rail = ref(false);

const user = computed(() => page.props.auth?.user);
const branches = computed(() => page.props.branches || page.props.catalogs?.branches || []);
const seesAllBranches = computed(() => page.props.auth?.sees_all_branches === true);
// Modo demo (config/app.php, DEMO_HIDE_BRANDING): oculta logo y nombre.
const hideBranding = computed(() => page.props.settings?.demo_hide_branding === true);
const institutionName = computed(() => page.props.settings?.institution_name || null);
const selectedBranch = ref(user.value?.branch_id ?? null);

// Navegación — iconos Lucide con propósito (DESIGN-SYSTEM §1).
// `can` = clave de permiso (C-2); si está presente, el ítem solo se muestra si el rol lo tiene.
// `feature` = feature flag de instalación (separación RIS/LIS); si está, el ítem se oculta
// cuando el flag correspondiente está apagado en Configuración del Sistema.
// `view` = llave del registro de vistas (control por usuario/rol, 3.ª capa). El resolver del
// backend (ViewAccess) ya incorpora el flag global y el permiso por rol; aquí solo se consume.
// `group` agrupa el menú en secciones del sidebar (rediseño: Principal/Gestión/Más).
const navItems = [
  // ENTRENAMIENTO — la casa del manual. Va ARRIBA A LA IZQUIERDA por decisión de producto
  // (plan del 29-ago §0.2), y por eso se saca de los grupos y se ancla bajo la marca: quien
  // no sabe usar el sistema no debería tener que recorrer el menú para encontrar el manual.
  { title: 'Entrenamiento', icon: GraduationCap, path: '/entrenamiento', view: 'menu.entrenamiento', group: 'Principal' },
  { title: 'Inicio', icon: LayoutDashboard, path: '/dashboard', group: 'Principal' },
  // AGENDAS (19-oct): quirófanos + consultorios en una pantalla; cada quien abre la suya
  // (agenda predefinida). AgendaQX se conserva como acceso directo a la de quirófanos.
  { title: 'Agendas', icon: CalendarDays, path: '/agendas', view: 'menu.agenda_qx', group: 'Principal' },
  { title: 'AgendaQX', icon: Scissors, path: '/agenda-qx', view: 'menu.agenda_qx', group: 'Principal' },
  { title: 'Lista de Trabajo', icon: ClipboardList, path: '/main', view: 'menu.worklist', group: 'Principal' },
  { title: 'Procedimientos', icon: FileText, path: '/interpretations', view: 'menu.interpretaciones', group: 'Principal' },
  { title: 'Pacientes', icon: Users, path: '/patients', also: ['/pre-registros'], view: 'menu.pacientes', group: 'Principal' },
  { title: 'Urgencias', icon: Siren, path: '/urgencias', view: 'menu.urgencias', group: 'Principal' },
  { title: 'Banco de Sangre', icon: Droplets, path: '/banco-sangre', view: 'menu.banco_sangre', group: 'Principal' },
  { title: 'Dietas', icon: Utensils, path: '/dietas', view: 'menu.dietas', group: 'Principal' },
  { title: 'Consulta Externa', icon: Stethoscope, path: '/consulta-externa', view: 'menu.consulta_externa', group: 'Principal' },
  { title: 'Interconsultas', icon: ArrowLeftRight, path: '/interconsultas', view: 'menu.interconsultas', group: 'Principal' },
  { title: 'Catálogos', icon: FolderCog, path: '/catalogs', view: 'menu.catalogos', group: 'Gestión' },
  { title: 'Tarjetas · Admin', icon: CreditCard, path: '/tarjetas-admin', view: 'menu.tarjetas', group: 'Gestión' },
  { title: 'Finanzas', icon: Wallet, path: '/finances', view: 'menu.finanzas', group: 'Gestión' },
  { title: 'Corte de Caja', icon: Calculator, path: '/corte', view: 'menu.corte', group: 'Gestión' },
  { title: 'Facturación', icon: ReceiptText, path: '/facturas', view: 'menu.facturacion', group: 'Gestión' },
  { title: 'Cotizaciones', icon: FileSpreadsheet, path: '/cotizaciones', view: 'menu.cotizaciones', group: 'Gestión' },
  { title: 'Config. Facturación', icon: BadgeDollarSign, path: '/emisores', view: 'menu.config_facturacion', group: 'Gestión' },
  { title: 'Reportes', icon: BarChart3, path: '/reports', view: 'menu.reportes', group: 'Gestión' },
  // Reporte semanal de terapias (SPEC §3). Entrada propia porque su público NO es el de
  // Reportes: lo ven admin, MÉDICO y ENFERMERÍA (decisión de producto, 2026-08-28), y
  // `menu.reportes` cuelga de `ver-reportes`, que es admin + capturista.
  { title: 'Reporte de Terapias', icon: HeartPulse, path: '/reportes/terapias', view: 'menu.reporte_terapias', group: 'Gestión' },
  { title: 'Inventarios', icon: Warehouse, path: '/inventory', view: 'menu.inventarios', group: 'Gestión' },
  // Libro de control de medicamentos controlados (COFEPRIS, art. 226 LGS fracc. I–III).
  // Entra al menú EN EL MISMO commit que la pantalla. Entrada propia y no una pestaña de
  // Inventarios: es el documento que una revisión pide por su nombre, y su llave de vista es
  // independiente para poder dárselo a la farmacia sin abrirle el almacén completo.
  { title: 'Libro de controlados', icon: BookLock, path: '/libro-controlados', view: 'menu.libro_controlados', group: 'Gestión' },
  // Proveedores (SPEC §3). Entrada propia y no una pestaña de Inventarios: la matriz de la
  // clínica se la abre a Admisión y a la Enfermera quirúrgica, que no entran al almacén.
  { title: 'Proveedores', icon: Truck, path: '/proveedores', view: 'menu.proveedores', group: 'Gestión' },
  // Médicos credencializados (SPEC §3). Entrada propia y no una pestaña de Catálogos: ahí el
  // médico es un renglón para imprimir un estudio; aquí es su expediente (profesional,
  // bancario, fiscal y documentos), y su público incluye a enfermería, que no entra a Catálogos.
  { title: 'Médicos', icon: Stethoscope, path: '/medicos', view: 'menu.medicos', group: 'Gestión' },
  // Personal + checador (art. 132 LFT). El kiosco NO va aquí: vive en otra computadora
  // (la tablet del mostrador) y se abre con target=_blank desde Asistencia.
  { title: 'Personal', icon: Fingerprint, path: '/personal', view: 'menu.personal', group: 'Gestión' },
  // Bitácoras por área (SPEC §3). Entra al menú EN EL MISMO commit que la pantalla: una
  // pantalla sin puerta es una pantalla que nadie usa.
  { title: 'Bitácoras', icon: NotebookPen, path: '/bitacoras', view: 'menu.bitacoras', group: 'Gestión' },
  { title: 'Convenios', icon: Handshake, path: '/convenios', view: 'menu.convenios', group: 'Gestión' },
  { title: 'Farmacia', icon: Pill, path: '/inventory?almacen=farmacia', view: 'menu.farmacia', group: 'Gestión' },
  { title: 'Marketing', icon: Megaphone, path: '/marketing', view: 'menu.marketing', group: 'Más' },
  { title: 'Doc. Legales', icon: FileCheck2, path: '/documentoslegales', view: 'menu.legales', group: 'Más' },
  { title: 'Derechos ARCO', icon: ShieldCheck, path: '/arco', view: 'menu.arco', group: 'Más' },
  { title: 'Créditos IA', icon: Activity, path: '/ai-credits', view: 'menu.creditos', group: 'Más' },
  // Perfiles de acceso (spec §2). Entra al menú EN EL MISMO commit que la pantalla. Solo la
  // ve el administrador: `menu.perfiles` es `admin_only` en el registro de vistas, así que
  // ni un perfil ni un override pueden encenderla para nadie más.
  { title: 'Perfiles de acceso', icon: KeyRound, path: '/perfiles', view: 'menu.perfiles', group: 'Más' },
  // Quién entró a ver la demostración (solo admin; `menu.visitas_demo` es admin_only).
  { title: 'Visitas a la demo', icon: Eye, path: '/visitas-demo', view: 'menu.visitas_demo', group: 'Más' },
  // Siempre visible: aquí es donde CADA persona cambia su propia contraseña. Las pestañas
  // de administración (Empresa, Región, Módulos) sí se ocultan dentro de la pantalla.
  { title: 'Configuración', icon: Settings, path: '/configuracion', group: 'Más' },
];

// Filtra por permisos del backend (C-2). Sin `can` = visible para todo autenticado.
// `adminOnly` = solo rol ADMIN (1) mientras C-2 migra a Policies/Gates.
// `feature` = feature flag de instalación (separación RIS/LIS).
const perms = computed(() => page.props.auth?.can ?? {});
const settings = computed(() => page.props.settings ?? {});
// Visibilidad efectiva por usuario/rol (3.ª capa). Sin `view` = siempre visible (Inicio, Configuración).
const views = computed(() => page.props.auth?.views ?? {});
const visibleNavItems = computed(() => navItems.filter(
  (i) => !i.view || views.value[i.view] === true,
));
// Entrenamiento se pinta aparte, anclado arriba a la izquierda bajo la marca. Sigue en
// `navItems` para que el título de la barra superior y el estado activo funcionen igual que
// en cualquier otra pantalla; solo se excluye de los grupos para no repetirlo.
const TRAINING_PATH = '/entrenamiento';
const trainingItem = computed(() => visibleNavItems.value.find((i) => i.path === TRAINING_PATH));
// Agrupa para el sidebar seccionado (Principal/Gestión/Más); oculta secciones vacías.
const navGroups = computed(() =>
  ['Principal', 'Gestión', 'Más']
    .map((title) => ({
      title,
      items: visibleNavItems.value.filter((i) => i.group === title && i.path !== TRAINING_PATH),
    }))
    .filter((g) => g.items.length),
);

const currentPath = computed(() => page.url.split('?')[0]);
const isActive = (path) =>
  path === '/dashboard' ? currentPath.value === '/dashboard' : currentPath.value.startsWith(path);

// `also`: rutas que pertenecen a esa sección aunque no empiecen con su ruta (p. ej. Pre-registros es de Pacientes).
const currentNav = computed(() => navItems.find((i) => isActive(i.path))
  ?? navItems.find((i) => (i.also ?? []).some((p) => currentPath.value.startsWith(p))));
const currentTitle = computed(() => currentNav.value?.title ?? 'Panel');
const currentIcon = computed(() => currentNav.value?.icon ?? LayoutDashboard);

const userInitials = computed(() => {
  const n = user.value?.name?.trim() ?? '';
  const parts = n.split(/\s+/);
  return ((parts[0]?.[0] ?? 'U') + (parts[1]?.[0] ?? '')).toUpperCase();
});

const userBranchName = computed(() => {
  if (!user.value?.branch_id) return 'Corporativo';
  return branches.value.find((b) => b.id === user.value.branch_id)?.name ?? 'Unidad';
});

const navigate = (path) => router.get(path, {}, { preserveState: true, preserveScroll: true });
// Al salir se tiran los respaldos locales de borradores clínicos (useAutosave): en un equipo
// compartido no deben quedar para quien entre después (revisión 2026-11-25).
const logout = () => {
  limpiarBorradoresLocales();
  router.post('/logout');
};

// ── Motor de alertas (campana): alertas manuales entre usuarios + sistema ────
const alertsOpen = ref(false);
const newAlertOpen = ref(false);
const alerts = ref([]);
const alertsUnread = ref(0);
const alertsMeta = ref({ users: [], roles: [], severities: {}, canBroadcast: false });
// B5: «Para: todos» solo para quien puede difundir; los demás escriben a una persona.
const alertError = ref('');
const alertForm = ref({ title: '', message: '', severity: 'info', target_user_id: null });
const alertSaving = ref(false);
const xsrf = () => decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');

// el refresco de la campana es lo único que corre sin que la persona haga nada. Si la
// sesión caducó, Laravel lo manda al login (302 → HTML) y antes eso se tragaba en silencio:
// la pantalla seguía viva y la persona se enteraba al guardar. Ahora se detiene y avisa.
// el autoguardado también lo detecta (evento SESSION_LOST_EVENT) y dispara este aviso.
const sessionLost = ref(false);
const isSessionLost = (res) => res.redirected || res.status === 401 || res.status === 419;
const onSessionLost = () => {
  sessionLost.value = true;
  clearInterval(alertsTimer);
};
const loadAlerts = async () => {
  if (sessionLost.value) return;
  try {
    const res = await fetch('/alerts', { headers: { Accept: 'application/json' } });
    if (isSessionLost(res)) return onSessionLost();
    if (!res.ok) return;
    const data = await res.json();
    alerts.value = data.alerts ?? [];
    alertsUnread.value = data.unread ?? 0;
    alertsMeta.value = { users: data.users ?? [], roles: data.roles ?? [], severities: data.severities ?? {}, canBroadcast: data.can_broadcast === true };
  } catch { /* silencioso: la campana no debe romper la app */ }
};
const toggleAlerts = () => {
  alertsOpen.value = !alertsOpen.value;
  if (alertsOpen.value) loadAlerts();
};
const postAlerts = (url, body) => fetch(url, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
  body: JSON.stringify(body),
});
const sendAlert = async () => {
  alertSaving.value = true;
  alertError.value = '';
  try {
    const res = await postAlerts('/alerts', alertForm.value);
    if (!res.ok) {
      const err = await res.json().catch(() => ({}));
      alertError.value = err.error || err.message || 'No se pudo enviar la alerta.';
    }
    if (res.ok) {
      alertForm.value = { title: '', message: '', severity: 'info', target_user_id: null };
      newAlertOpen.value = false;
      await loadAlerts();
    }
  } finally { alertSaving.value = false; }
};
const markAlertRead = async (a) => {
  if (a.read) return;
  await postAlerts('/alerts/read', { alert_id: a.id });
  a.read = true;
  alertsUnread.value = Math.max(0, alertsUnread.value - 1);
};
const markAllAlertsRead = async () => {
  await postAlerts('/alerts/read', {});
  alerts.value.forEach((a) => { a.read = true; });
  alertsUnread.value = 0;
};
// Seguimientos activos: pin verde en el header de TODAS las pantallas.
// Carga bajo demanda (al montar y al abrir), nunca en props: no engorda cada respuesta.
const canSeePinned = computed(() => perms.value.pacientes === true);
const pinnedOpen = ref(false);
const pinned = ref([]);
const pinnedCount = ref(0);
const loadPinned = async () => {
  if (!canSeePinned.value) return;
  try {
    const res = await fetch('/pinned-patients', { headers: { Accept: 'application/json' } });
    if (isSessionLost(res)) return onSessionLost();
    if (!res.ok) return;
    const data = await res.json();
    pinned.value = data.patients ?? [];
    pinnedCount.value = data.count ?? 0;
  } catch { /* silencioso: el atajo nunca debe romper el layout */ }
};
const togglePinned = () => {
  pinnedOpen.value = !pinnedOpen.value;
  if (pinnedOpen.value) loadPinned();
};
const goToPinned = (p) => {
  pinnedOpen.value = false;
  router.get(`/patients/${p.patient_id}/expediente`);
};
// Nivel (resuelto en el backend) → punto de color.
const pinnedDot = (level) => ({
  critical: 'bg-rose-500',
  warning: 'bg-amber-500',
  success: 'bg-emerald-500',
}[level] ?? 'bg-sky-500');
const pinnedLabel = (s) => ({ Critico: 'Crítico', Observacion: 'Observación' }[s] ?? s);
let alertsTimer = null;
onMounted(() => {
  // Respaldos locales de OTRA persona (sesión que expiró sin «Salir» en un equipo compartido).
  limpiarBorradoresLocales(user.value?.id ?? null);
  loadAlerts();
  loadPinned();
  alertsTimer = setInterval(loadAlerts, 90000); // refresco del contador cada 90 s

  // En pantallas angostas (celular, tableta en vertical) el menú de 256 px se come casi toda
  // la pantalla y deja el contenido en una columna ilegible. Se arranca PLEGADO ahí, y sigue
  // siendo un interruptor: quien quiera el menú completo lo abre. Salió de la zona
  // «Entrenamiento» —un manual que no se puede leer en el celular no sirve de nada—, pero
  // vale para todas las pantallas. En escritorio no cambia nada.
  if (typeof window !== 'undefined' && window.innerWidth < 1024) {
    rail.value = true;
  }
});
onBeforeUnmount(() => clearInterval(alertsTimer));
const changeBranch = () =>
  router.get(currentPath.value, { branch_id: selectedBranch.value }, { preserveState: true, preserveScroll: true });
</script>

<template>
  <div class="app-shell flex min-h-screen">
    <!-- Sidebar claro -->
    <aside
      :class="cn(
        'flex shrink-0 flex-col border-r border-border bg-card transition-[width] duration-150 ease-out',
        rail ? 'w-16' : 'w-64',
      )"
    >
      <!-- Marca de la clínica — símbolo (config/brand.php) y nombre (Configuración → Datos de la
           empresa); oculta en modo demo sin marca -->
      <div class="flex h-16 items-center gap-3 border-b border-border px-4">
        <img v-if="!hideBranding && page.props.brand?.symbol" :src="page.props.brand.symbol" :alt="institutionName || ''"
          class="h-8 w-8 shrink-0 object-contain" />
        <div v-if="!hideBranding && institutionName" v-show="!rail" class="min-w-0 leading-tight">
          <div class="line-clamp-2 font-display text-[15px] font-bold tracking-tight text-foreground">{{ institutionName }}</div>
        </div>
      </div>

      <!-- ENTRENAMIENTO — arriba a la izquierda, pegado a la marca y antes de todo lo demás.
           Es el primer elemento que encuentra quien no sabe usar el sistema (plan §0.2). -->
      <div v-if="trainingItem" class="border-b border-border px-3 py-3">
        <button
          type="button"
          @click="navigate(trainingItem.path)"
          :title="rail ? 'Entrenamiento — manuales del sistema' : undefined"
          :class="cn(
            'flex w-full items-center gap-3 rounded-[10px] border px-3 py-2.5 text-sm transition-colors duration-150 ease-out',
            'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary',
            isActive(trainingItem.path)
              ? 'border-primary bg-teal-50 font-semibold text-primary'
              : 'border-teal-200 bg-teal-50/50 font-semibold text-primary hover:bg-teal-50',
            rail && 'justify-center px-0',
          )"
        >
          <component :is="trainingItem.icon" class="h-[19px] w-[19px] shrink-0 text-primary" />
          <span v-show="!rail" class="min-w-0 flex-1 text-left leading-tight">
            <span class="block truncate">Entrenamiento</span>
            <span class="block truncate text-[10px] font-medium text-muted-foreground">Manuales del sistema</span>
          </span>
        </button>
      </div>

      <!-- Navegación seccionada -->
      <nav class="flex-1 space-y-0.5 overflow-y-auto px-3 py-3">
        <template v-for="group in navGroups" :key="group.title">
          <div v-show="!rail" class="px-3 pb-1 pt-3 text-[10px] font-bold uppercase tracking-wider text-muted-foreground/70">
            {{ group.title }}
          </div>
          <button
            v-for="item in group.items"
            :key="item.path"
            type="button"
            @click="navigate(item.path)"
            :title="rail ? item.title : undefined"
            :class="cn(
              'relative flex w-full items-center gap-3 rounded-[10px] px-3 py-2.5 text-sm transition-colors duration-150 ease-out',
              'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary',
              isActive(item.path)
                ? 'bg-teal-50 font-semibold text-primary'
                : 'font-medium text-muted-foreground hover:bg-muted hover:text-foreground',
              rail && 'justify-center',
            )"
          >
            <span v-if="isActive(item.path)" class="absolute inset-y-1 left-0 w-[3px] rounded-r-full bg-primary"></span>
            <component :is="item.icon" :class="cn('h-[19px] w-[19px] shrink-0', isActive(item.path) ? 'text-primary' : 'text-slate-400')" />
            <span v-show="!rail" class="truncate">{{ item.title }}</span>
          </button>
        </template>
      </nav>

      <!-- Pie: pill de usuario (avatar + nombre + salir) -->
      <div v-if="user" class="border-t border-border p-3">
        <div class="flex items-center gap-3 rounded-xl bg-muted px-3 py-2.5" :class="{ 'justify-center': rail }">
          <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-semibold text-white">
            {{ userInitials }}
          </div>
          <div v-show="!rail" class="min-w-0 flex-1">
            <div class="truncate text-sm font-semibold text-foreground" :title="user.name">{{ user.name }}</div>
            <div class="truncate text-[11px] text-muted-foreground">{{ user.role_label }}</div>
          </div>
          <button
            v-show="!rail"
            type="button"
            @click="logout"
            title="Cerrar sesión"
            class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-rose-50 hover:text-rose-600 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-400"
          >
            <LogOut class="h-[18px] w-[18px]" />
          </button>
        </div>
      </div>
    </aside>

    <!-- Columna principal -->
    <div class="flex min-w-0 flex-1 flex-col">
      <!-- Topbar claro -->
      <header class="flex h-16 shrink-0 items-center gap-3 border-b border-border bg-card px-5">
        <button
          type="button"
          @click="rail = !rail"
          class="flex h-9 w-9 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
        >
          <PanelLeft class="h-[18px] w-[18px]" />
        </button>
        <component :is="currentIcon" class="h-5 w-5 text-primary" />
        <h1 class="font-display text-lg font-bold tracking-tight text-foreground">{{ currentTitle }}</h1>

        <div class="ml-auto flex items-center gap-2.5">
          <!-- Pill de unidad: select para quien ve todas; estático para los demás -->
          <div class="flex h-9 items-center gap-2 rounded-full border border-border bg-card pl-3 pr-2 text-sm text-foreground">
            <MapPin class="h-4 w-4 text-primary" />
            <template v-if="seesAllBranches && branches.length">
              <select
                v-model="selectedBranch"
                @change="changeBranch"
                class="cursor-pointer appearance-none border-0 bg-transparent pr-4 text-sm font-medium text-foreground focus:outline-none"
              >
                <option :value="null">Todas las unidades</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </select>
              <ChevronDown class="-ml-5 h-4 w-4 pointer-events-none text-muted-foreground" />
            </template>
            <span v-else class="text-sm font-medium">{{ userBranchName }}</span>
          </div>

          <!-- Pin verde: seguimientos activos del usuario (todas las pantallas) -->
          <div v-if="canSeePinned" class="relative">
            <button
              type="button"
              title="Seguimientos activos"
              class="relative flex h-9 w-9 items-center justify-center rounded-full border border-border text-emerald-600 transition-colors hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              @click="togglePinned"
            >
              <Pin class="h-[18px] w-[18px]" />
              <span v-if="pinnedCount" class="absolute -right-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-emerald-600 px-1 text-[10px] font-semibold text-white">
                {{ pinnedCount > 9 ? '9+' : pinnedCount }}
              </span>
            </button>
            <div v-if="pinnedOpen" class="absolute right-0 z-40 mt-2 w-80 overflow-hidden rounded-xl border border-border bg-card shadow-lg">
              <div class="flex items-center justify-between border-b border-border px-4 py-2.5">
                <h3 class="flex items-center gap-2 text-sm font-semibold text-foreground">
                  <Pin class="h-4 w-4 text-emerald-600" /> Seguimientos activos
                </h3>
                <button type="button" class="text-xs font-medium text-primary hover:underline" @click="pinnedOpen = false; router.get('/patients')">
                  Ver pacientes
                </button>
              </div>
              <div class="max-h-80 overflow-y-auto">
                <button v-for="p in pinned" :key="p.id" type="button"
                  class="flex w-full items-center gap-2.5 border-b border-border/60 px-4 py-2.5 text-left transition-colors hover:bg-muted/40"
                  @click="goToPinned(p)">
                  <span class="h-2 w-2 shrink-0 rounded-full" :class="pinnedDot(p.level)"></span>
                  <span class="min-w-0 flex-1">
                    <span class="block truncate text-sm font-medium text-foreground">{{ p.name }}</span>
                    <span v-if="p.reason" class="block truncate text-xs text-muted-foreground">{{ p.reason }}</span>
                  </span>
                  <span class="shrink-0 text-[11px] text-muted-foreground">{{ pinnedLabel(p.status) }}</span>
                </button>
                <div v-if="!pinned.length" class="px-4 py-8 text-center">
                  <p class="text-xs text-muted-foreground">Sin pacientes fijados.</p>
                  <p class="text-[11px] text-muted-foreground/70">Fíjalos desde su expediente.</p>
                </div>
              </div>
            </div>
          </div>

          <!-- Campana: motor de alertas (manuales entre usuarios + sistema) -->
          <div class="relative">
            <button
              type="button"
              class="relative flex h-9 w-9 items-center justify-center rounded-full border border-border text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              @click="toggleAlerts"
            >
              <Bell class="h-[18px] w-[18px]" />
              <span v-if="alertsUnread" class="absolute -right-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-rose-600 px-1 text-[10px] font-semibold text-white">
                {{ alertsUnread > 9 ? '9+' : alertsUnread }}
              </span>
            </button>
            <div v-if="alertsOpen" class="absolute right-0 z-40 mt-2 w-96 overflow-hidden rounded-xl border border-border bg-card shadow-lg">
              <div class="flex items-center justify-between border-b border-border px-4 py-2.5">
                <h3 class="text-sm font-semibold text-foreground">Alertas</h3>
                <div class="flex items-center gap-3">
                  <button v-if="alertsUnread" type="button" class="text-xs font-medium text-primary hover:underline" @click="markAllAlertsRead">Marcar todas leídas</button>
                  <button type="button" class="text-xs font-medium text-primary hover:underline" @click="newAlertOpen = !newAlertOpen">
                    {{ newAlertOpen ? 'Cancelar' : '+ Nueva alerta' }}
                  </button>
                </div>
              </div>

              <!-- Crear alerta manual -->
              <div v-if="newAlertOpen" class="space-y-2 border-b border-border bg-muted/20 px-4 py-3">
                <input v-model="alertForm.title" placeholder="Título de la alerta"
                  class="w-full rounded-md border border-border bg-card px-2.5 py-1.5 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
                <textarea v-model="alertForm.message" rows="2" placeholder="Mensaje (opcional)"
                  class="w-full rounded-md border border-border bg-card px-2.5 py-1.5 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"></textarea>
                <div class="flex gap-2">
                  <select v-model="alertForm.severity" class="flex-1 rounded-md border border-border bg-card px-2 py-1.5 text-xs text-foreground">
                    <option v-for="(label, val) in alertsMeta.severities" :key="val" :value="val">{{ label }}</option>
                  </select>
                  <select v-model="alertForm.target_user_id" class="flex-1 rounded-md border border-border bg-card px-2 py-1.5 text-xs text-foreground">
                    <option v-if="alertsMeta.canBroadcast" :value="null">Para: todos</option>
                    <option v-else :value="null" disabled>Para: elija a una persona</option>
                    <option v-for="u in alertsMeta.users" :key="u.id" :value="u.id">{{ u.name }}</option>
                  </select>
                </div>
                <p v-if="alertError" class="text-xs text-rose-600">{{ alertError }}</p>
                <button type="button" :disabled="!alertForm.title || alertSaving || (!alertsMeta.canBroadcast && !alertForm.target_user_id)"
                  class="w-full rounded-md bg-primary px-3 py-1.5 text-sm font-medium text-white transition-opacity disabled:opacity-50"
                  @click="sendAlert">Enviar alerta</button>
              </div>

              <!-- Lista -->
              <div class="max-h-96 overflow-y-auto">
                <button v-for="a in alerts" :key="a.id" type="button"
                  class="flex w-full items-start gap-2.5 border-b border-border/60 px-4 py-2.5 text-left transition-colors hover:bg-muted/40"
                  :class="a.read ? 'opacity-60' : ''"
                  @click="markAlertRead(a)">
                  <span class="mt-1 h-2 w-2 shrink-0 rounded-full"
                    :class="a.severity === 'critical' ? 'bg-rose-500' : (a.severity === 'warning' ? 'bg-amber-500' : 'bg-sky-500')"></span>
                  <span class="min-w-0">
                    <span class="block truncate text-sm font-medium text-foreground">{{ a.title }}</span>
                    <span v-if="a.message" class="block text-xs text-muted-foreground">{{ a.message }}</span>
                    <span class="block text-[10px] text-muted-foreground">{{ a.creator ?? 'Sistema' }} · {{ new Date(a.created_at).toLocaleString('es-MX', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) }}</span>
                  </span>
                </button>
                <p v-if="!alerts.length" class="px-4 py-6 text-center text-xs text-muted-foreground">Sin alertas.</p>
              </div>
            </div>
          </div>

          <!-- Bloque de usuario -->
          <div class="flex items-center gap-2.5 pl-1">
            <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-semibold text-white">
              {{ userInitials }}
            </div>
            <div class="hidden leading-tight md:block">
              <div class="text-sm font-semibold text-foreground">{{ user?.name }}</div>
              <div class="text-[11px] text-muted-foreground">{{ user?.role_label }} · {{ userBranchName }}</div>
            </div>
          </div>
        </div>
      </header>

      <!-- Contenido -->
      <main class="flex-1 overflow-y-auto bg-background p-6">
        <!-- la sesión caducó; se avisa antes de que la persona capture y pierda lo escrito. -->
        <div
          v-if="sessionLost"
          class="mb-4 flex items-start gap-2 rounded-md border border-[var(--danger)] bg-[var(--danger)]/10 px-4 py-3"
          role="alert"
        >
          <TriangleAlert class="mt-0.5 h-4 w-4 shrink-0 text-[var(--danger)]" />
          <div class="text-sm text-foreground">
            <p class="font-medium text-[var(--danger)]">Tu sesión se cerró por inactividad.</p>
            <p class="mt-0.5">
              Lo que captures en esta pantalla ya no se va a guardar. Copia lo que tengas sin
              guardar y vuelve a iniciar sesión.
            </p>
            <Button size="sm" class="mt-2" @click="router.visit('/login')">Iniciar sesión</Button>
          </div>
        </div>
        <!-- Cuenta sin unidad: lo dice el sistema, no lo adivina la persona. -->
        <div
          v-if="$page.props.auth?.user?.sin_unidad"
          class="mb-4 flex items-start gap-2 rounded-md border border-[var(--danger)] bg-[var(--danger)]/10 px-4 py-3"
          role="alert"
        >
          <TriangleAlert class="mt-0.5 h-4 w-4 shrink-0 text-[var(--danger)]" />
          <div class="text-sm text-foreground">
            <p class="font-medium text-[var(--danger)]">Tu cuenta no tiene unidad asignada.</p>
            <p class="mt-0.5">
              Hasta que administración te asigne una, las pantallas se ven vacías aunque haya
              trabajo: el sistema no sabe de qué unidad mostrarte. Se asigna en
              Configuración → Usuarios.
            </p>
          </div>
        </div>
        <slot />
      </main>
    </div>
  </div>
</template>
