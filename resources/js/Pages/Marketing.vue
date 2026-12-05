<template>
  <AppLayout>
    <div class="mx-auto max-w-[1400px] space-y-6">
      <!-- Feedback de éxito -->
      <Card v-if="successMessage" class="cr-rise border-emerald-200 bg-emerald-50/60">
        <CardContent class="flex items-center gap-2 py-3 text-sm font-medium text-emerald-700">
          <CheckCircle2 class="h-4 w-4 shrink-0" />
          {{ successMessage }}
        </CardContent>
      </Card>

      <!-- Cabecera -->
      <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <span class="text-xs font-medium uppercase tracking-wider text-primary">Marketing y promociones</span>
          <h1 class="mt-1 text-2xl font-semibold text-foreground">Páginas de campaña</h1>
          <p class="mt-1 text-sm text-muted-foreground">
            Cree y administre campañas promocionales públicas y compártalas con sus pacientes por WhatsApp.
          </p>
        </div>
        <Button v-if="canCreate" variant="primary" @click="openCreateModal">
          <Plus class="h-4 w-4" />
          Nueva página
        </Button>
      </div>

      <!-- CRM ligero: embudo de leads (la cirugía electiva empieza en un lead) -->
      <Card class="cr-rise overflow-hidden">
        <div class="flex items-center justify-between border-b border-border px-4 py-3">
          <div>
            <h2 class="text-sm font-semibold text-foreground">Embudo de pacientes (CRM)</h2>
            <p class="text-xs text-muted-foreground">Leads de WhatsApp/Instagram/referidas: del primer contacto a la cirugía.</p>
          </div>
          <Button v-if="canCreate" variant="primary" size="sm" @click="leadModal = true"><Plus class="h-4 w-4" /> Nuevo lead</Button>
        </div>
        <div class="grid grid-cols-2 gap-2 px-4 py-3 sm:grid-cols-6">
          <div v-for="(label, key) in leadStatuses" :key="key" class="rounded-md border border-border bg-muted/30 px-2 py-1.5 text-center">
            <div class="text-lg font-semibold tabular-nums text-foreground">{{ leadCountBy[key] || 0 }}</div>
            <div class="text-[11px] text-muted-foreground">{{ label }}</div>
          </div>
        </div>
        <Table v-if="leads.length">
          <TableHeader><TableRow>
            <TableHead>Nombre</TableHead><TableHead>Origen</TableHead><TableHead>Interés</TableHead>
            <TableHead>Estado</TableHead><TableHead>Próxima acción</TableHead><TableHead class="text-right">Acciones</TableHead>
          </TableRow></TableHeader>
          <TableBody>
            <TableRow v-for="lead in leads" :key="lead.id">
              <TableCell class="font-medium text-foreground">{{ lead.name }}<div v-if="lead.phone" class="text-xs text-muted-foreground">{{ lead.phone }}</div></TableCell>
              <TableCell class="text-muted-foreground">{{ leadSources[lead.source] || lead.source }}</TableCell>
              <TableCell class="text-muted-foreground">{{ lead.study_type?.name || '—' }}</TableCell>
              <TableCell>
                <select :value="lead.status" class="rounded border border-border bg-background px-2 py-1 text-xs" @change="updateLeadStatus(lead, $event.target.value)">
                  <option v-for="(label, key) in leadStatuses" :key="key" :value="key">{{ label }}</option>
                </select>
              </TableCell>
              <TableCell class="font-mono text-xs tabular-nums">{{ (lead.next_action_at || '').slice(0, 10) || '—' }}</TableCell>
              <TableCell class="text-right whitespace-nowrap">
                <Button v-if="!lead.converted_patient_id" variant="ghost" size="sm" class="text-xs" title="Convertir a paciente" @click="convertLead(lead)">A paciente</Button>
                <Badge v-else tone="emerald" class="mr-1">Paciente #{{ lead.converted_patient_id }}</Badge>
                <Button variant="ghost" size="icon" class="h-7 w-7 text-destructive" @click="deleteLead(lead)"><Trash2 class="h-3.5 w-3.5" /></Button>
              </TableCell>
            </TableRow>
          </TableBody>
        </Table>
        <p v-else class="px-4 py-6 text-center text-sm text-muted-foreground">Sin leads en el embudo. Registre el primer contacto con "Nuevo lead".</p>
      </Card>

      <!-- Diálogo: nuevo lead -->
      <Dialog v-model:open="leadModal" variant="modal" title="Nuevo lead" content-class="max-w-md">
        <template #default="{ close }">
          <div class="flex flex-col">
            <div class="shrink-0 border-b border-border px-6 py-4"><h2 class="text-base font-semibold text-foreground">Nuevo lead</h2></div>
            <div class="flex-1 space-y-4 px-6 py-5">
              <div class="space-y-1.5"><Label>Nombre*</Label><Input v-model="leadForm.name" placeholder="Nombre del prospecto" /></div>
              <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1.5"><Label>Teléfono</Label><Input v-model="leadForm.phone" /></div>
                <div class="space-y-1.5"><Label>Origen</Label>
                  <select v-model="leadForm.source" class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm">
                    <option v-for="(label, key) in leadSources" :key="key" :value="key">{{ label }}</option>
                  </select>
                </div>
              </div>
              <div class="space-y-1.5"><Label>Procedimiento de interés</Label>
                <select v-model.number="leadForm.study_type_id" class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm">
                  <option :value="null">—</option>
                  <option v-for="svc in leadServices" :key="svc.id" :value="svc.id">{{ svc.name }}</option>
                </select>
              </div>
              <div class="space-y-1.5"><Label>Próxima acción</Label><Input v-model="leadForm.next_action_at" type="date" /></div>
              <div class="space-y-1.5"><Label>Notas</Label><Textarea v-model="leadForm.notes" rows="2" /></div>
            </div>
            <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
              <Button variant="secondary" @click="close">Cancelar</Button>
              <Button variant="primary" :disabled="!leadForm.name" @click="saveLead(close)"><Save class="h-4 w-4" /> Guardar</Button>
            </div>
          </div>
        </template>
      </Dialog>

      <!-- Diálogo: convertir lead en paciente. La fecha de nacimiento es obligatoria en el
           expediente (NOM-004), así que se pide aquí en vez de abrir una ficha incompleta. -->
      <Dialog v-model:open="convertModal" variant="modal" title="Convertir a paciente" content-class="max-w-md">
        <template #default="{ close }">
          <div class="flex flex-col">
            <div class="shrink-0 border-b border-border px-6 py-4">
              <h2 class="text-base font-semibold text-foreground">Convertir a paciente</h2>
              <p class="mt-1 text-sm text-muted-foreground">Se abrirá el expediente de <strong>{{ convertForm.name }}</strong>. El resto de la ficha se completa en admisión.</p>
            </div>
            <div class="flex-1 space-y-4 px-6 py-5">
              <div class="space-y-1.5">
                <Label>Fecha de nacimiento*</Label>
                <Input v-model="convertForm.birth_date" type="date" />
                <p class="text-xs text-muted-foreground">Obligatoria para el expediente clínico (NOM-004).</p>
              </div>
              <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1.5"><Label>Género</Label>
                  <select v-model="convertForm.gender" class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm">
                    <option value="F">Femenino</option>
                    <option value="M">Masculino</option>
                    <option value="Otro">Otro</option>
                  </select>
                </div>
                <div class="space-y-1.5"><Label>Municipio</Label><Input v-model="convertForm.municipality" placeholder="Chihuahua" /></div>
              </div>
            </div>
            <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
              <Button variant="secondary" @click="close">Cancelar</Button>
              <Button variant="primary" :disabled="!convertForm.birth_date" @click="submitConvert(close)"><Save class="h-4 w-4" /> Crear paciente</Button>
            </div>
          </div>
        </template>
      </Dialog>

      <!-- Tabla densa de campañas -->
      <Card v-if="pages.length > 0" class="cr-rise overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow class="hover:bg-transparent">
              <TableHead>Título</TableHead>
              <TableHead>Slug</TableHead>
              <TableHead>Creado</TableHead>
              <TableHead>Estado</TableHead>
              <TableHead>URL pública</TableHead>
              <TableHead class="text-right">Acciones</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            <TableRow v-for="page in pages" :key="page.id">
              <TableCell class="max-w-[260px]">
                <span class="block truncate font-medium text-foreground">{{ page.title }}</span>
              </TableCell>
              <TableCell>
                <span class="font-mono text-xs text-muted-foreground">{{ page.slug }}</span>
              </TableCell>
              <TableCell class="whitespace-nowrap text-muted-foreground">
                {{ formatDate(page.created_at) }}
              </TableCell>
              <TableCell>
                <Badge :tone="page.active ? 'emerald' : 'neutral'">
                  {{ page.active ? 'Activo' : 'Inactivo' }}
                </Badge>
              </TableCell>
              <TableCell class="max-w-[220px]">
                <span class="block truncate font-mono text-xs text-primary">/mk/ver/{{ page.slug }}</span>
              </TableCell>
              <TableCell class="text-right">
                <div class="flex items-center justify-end gap-1">
                  <Button variant="ghost" size="icon" @click="copyLink(page.slug)" title="Copiar enlace">
                    <Copy class="h-4 w-4" />
                  </Button>
                  <Button
                    variant="ghost"
                    size="icon"
                    class="text-emerald-600 hover:bg-emerald-50 hover:text-emerald-700"
                    @click="shareWhatsApp(page)"
                    title="Compartir por WhatsApp"
                  >
                    <MessageCircle class="h-4 w-4" />
                  </Button>
                  <Button variant="ghost" size="icon" @click="copyLink(page.slug)" title="Ver enlace público">
                    <ExternalLink class="h-4 w-4" />
                  </Button>
                  <Button v-if="canEdit" variant="ghost" size="icon" @click="openEditModal(page)" title="Editar">
                    <Pencil class="h-4 w-4" />
                  </Button>
                  <Button
                    variant="ghost"
                    size="icon"
                    class="text-rose-600 hover:bg-rose-50 hover:text-rose-700"
                    @click="confirmDelete(page)"
                    title="Eliminar"
                  >
                    <Trash2 class="h-4 w-4" />
                  </Button>
                </div>
              </TableCell>
            </TableRow>
          </TableBody>
        </Table>
      </Card>

      <!-- Estado vacío -->
      <Card v-else class="cr-rise">
        <CardContent class="flex flex-col items-center py-16 text-center">
          <div class="mb-4 flex h-14 w-14 items-center justify-center rounded-lg bg-teal-50 text-primary">
            <Megaphone class="h-7 w-7" />
          </div>
          <h2 class="text-lg font-semibold text-foreground">No hay páginas de marketing registradas</h2>
          <p class="mt-1 max-w-md text-sm text-muted-foreground">
            Comience a promover promociones de temporada, ofertas corporativas y paquetes clínicos
            agregando su primera página pública.
          </p>
          <Button v-if="canCreate" variant="primary" class="mt-6" @click="openCreateModal">
            <Plus class="h-4 w-4" />
            Crear primera página
          </Button>
        </CardContent>
      </Card>
    </div>

    <!-- ALTA -->
    <Dialog v-model:open="createModal" variant="modal" title="Nueva página de campaña" content-class="max-w-2xl">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Nueva página de campaña</h2>
            <p class="mt-1 text-sm text-muted-foreground">Defina el contenido público de la promoción.</p>
          </div>

          <form class="flex-1 space-y-4 overflow-y-auto px-6 py-5" @submit.prevent="saveNewPage">
            <div class="space-y-1.5">
              <Label>Título de la campaña / promoción</Label>
              <Input
                v-model="createFormPayload.title"
                placeholder="Ej. Promoción de primavera en resonancias"
                required
              />
            </div>

            <div class="space-y-1.5">
              <Label>Contenido público</Label>
              <Textarea
                v-model="createFormPayload.content"
                rows="8"
                placeholder="Escriba los detalles, precios, condiciones y fechas de vigencia de la promoción..."
                required
              />
            </div>

            <label class="flex items-center gap-2.5 text-sm text-foreground">
              <input v-model="createFormPayload.active" type="checkbox" class="cr-check" />
              Página activa (visible públicamente de inmediato)
            </label>
          </form>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveNewPage(close)">
              <Plus class="h-4 w-4" />
              Crear página
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- EDICIÓN -->
    <Dialog v-model:open="editModal" variant="modal" title="Editar página de campaña" content-class="max-w-2xl">
      <template #default="{ close }">
        <div v-if="selectedPage" class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Editar página de campaña</h2>
            <p class="mt-1 text-sm text-muted-foreground">Actualice el contenido o el slug público.</p>
          </div>

          <form class="flex-1 space-y-4 overflow-y-auto px-6 py-5" @submit.prevent="updatePage">
            <div class="space-y-1.5">
              <Label>Título</Label>
              <Input v-model="editFormPayload.title" required />
            </div>

            <div class="space-y-1.5">
              <Label>Slug de URL (SEO)</Label>
              <Input v-model="editFormPayload.slug" required />
              <p class="text-xs text-muted-foreground">
                Se convertirá automáticamente a formato web (ej. promocion-otono).
              </p>
            </div>

            <div class="space-y-1.5">
              <Label>Contenido</Label>
              <Textarea v-model="editFormPayload.content" rows="8" required />
            </div>

            <label class="flex items-center gap-2.5 text-sm text-foreground">
              <input v-model="editFormPayload.active" type="checkbox" class="cr-check" />
              Página activa
            </label>
          </form>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="updatePage(close)">
              <Save class="h-4 w-4" />
              Guardar cambios
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- BORRADO -->
    <Dialog v-model:open="deleteModal" variant="modal" title="Eliminar página" content-class="max-w-md">
      <template #default="{ close }">
        <div v-if="selectedPage" class="flex flex-col">
          <div class="flex items-start gap-3 px-6 py-5">
            <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-rose-50 text-rose-600">
              <AlertCircle class="h-5 w-5" />
            </div>
            <div>
              <h2 class="text-base font-semibold text-foreground">¿Eliminar página?</h2>
              <p class="mt-1 text-sm text-muted-foreground">
                ¿Está seguro de que desea eliminar la página
                <strong class="text-foreground">"{{ selectedPage.title }}"</strong>? Esta acción no se puede
                deshacer y los enlaces compartidos dejarán de funcionar.
              </p>
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="destructive" @click="deletePage(close)">
              <Trash2 class="h-4 w-4" />
              Eliminar permanentemente
            </Button>
          </div>
        </div>
      </template>
    </Dialog>
  </AppLayout>
</template>

<script>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useCaps } from '@/composables/useCaps';
import {
  Plus, Copy, ExternalLink, MessageCircle, Pencil, Trash2,
  Megaphone, Save, AlertCircle, CheckCircle2,
} from 'lucide-vue-next';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Textarea } from '@/Components/ui/textarea';
import { Label } from '@/Components/ui/label';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import { Dialog } from '@/Components/ui/dialog';

export default {
  components: {
    AppLayout,
    Plus, Copy, ExternalLink, MessageCircle, Pencil, Trash2,
    Megaphone, Save, AlertCircle, CheckCircle2,
    Card, CardContent, Button, Badge, Input, Textarea, Label,
    Table, TableHeader, TableBody, TableRow, TableHead, TableCell,
    Dialog,
  },
  props: {
    pages: Array,
    successMessage: String,
    leads: { type: Array, default: () => [] },
    leadSources: { type: Object, default: () => ({}) },
    leadStatuses: { type: Object, default: () => ({}) },
    leadServices: { type: Array, default: () => [] },
  },
  data() {
    return {
      createModal: false,
      editModal: false,
      deleteModal: false,
      leadModal: false,
      leadForm: { name: '', phone: '', source: 'whatsapp', study_type_id: null, next_action_at: '', notes: '' },
      convertModal: false,
      convertForm: { id: null, name: '', birth_date: '', gender: 'F', municipality: 'CHIHUAHUA' },
      selectedPage: null,
      createFormPayload: {
        title: '',
        content: '',
        active: true,
      },
      editFormPayload: {
        id: null,
        title: '',
        slug: '',
        content: '',
        active: true,
      }
    };
  },
  computed: {
    leadCountBy() {
      const acc = {};
      (this.leads || []).forEach((l) => { acc[l.status] = (acc[l.status] || 0) + 1; });
      return acc;
    },
    caps() {
      return this.$page.props.auth?.caps?.['menu.marketing'] ?? {};
    },
    canCreate() {
      return this.caps.crear !== false;
    },
    canEdit() {
      return this.caps.editar !== false;
    },
  },
  methods: {
    saveLead(close) {
      router.post('/marketing/leads', this.leadForm, { preserveScroll: true, onSuccess: () => { this.leadForm = { name: '', phone: '', source: 'whatsapp', study_type_id: null, next_action_at: '', notes: '' }; close(); } });
    },
    updateLeadStatus(lead, status) {
      router.post(`/marketing/leads/${lead.id}`, { status }, { preserveScroll: true });
    },
    convertLead(lead) {
      // Abre el diálogo para capturar la fecha de nacimiento (obligatoria en el expediente).
      this.convertForm = { id: lead.id, name: lead.name, birth_date: '', gender: 'F', municipality: 'CHIHUAHUA' };
      this.convertModal = true;
    },
    submitConvert(close) {
      router.post(`/marketing/leads/${this.convertForm.id}/convert`, {
        birth_date: this.convertForm.birth_date,
        gender: this.convertForm.gender,
        municipality: this.convertForm.municipality,
      }, { preserveScroll: true, onSuccess: () => close() });
    },
    deleteLead(lead) {
      if (!confirm(`¿Eliminar el lead "${lead.name}"?`)) return;
      router.delete(`/marketing/leads/${lead.id}`, { preserveScroll: true });
    },
    logout() {
      router.post('/logout');
    },
    formatDate(dateStr) {
      if (!dateStr) return '';
      const date = new Date(dateStr);
      return date.toLocaleDateString('es-MX', {
        day: '2-digit',
        month: 'short',
        year: 'numeric'
      });
    },
    openCreateModal() {
      this.createFormPayload = {
        title: '',
        content: '',
        active: true,
      };
      this.createModal = true;
    },
    saveNewPage(close) {
      router.post('/marketing', this.createFormPayload, {
        onSuccess: () => {
          if (typeof close === 'function') close();
          else this.createModal = false;
        }
      });
    },
    openEditModal(page) {
      this.selectedPage = page;
      this.editFormPayload = {
        id: page.id,
        title: page.title,
        slug: page.slug,
        content: page.content,
        active: page.active,
      };
      this.editModal = true;
    },
    updatePage(close) {
      router.post(`/marketing/${this.editFormPayload.id}`, this.editFormPayload, {
        onSuccess: () => {
          if (typeof close === 'function') close();
          else this.editModal = false;
        }
      });
    },
    confirmDelete(page) {
      this.selectedPage = page;
      this.deleteModal = true;
    },
    deletePage(close) {
      router.delete(`/marketing/${this.selectedPage.id}`, {
        onSuccess: () => {
          if (typeof close === 'function') close();
          else this.deleteModal = false;
        }
      });
    },
    copyLink(slug) {
      const fullUrl = `${window.location.origin}/mk/ver/${slug}`;
      navigator.clipboard.writeText(fullUrl).then(() => {
        alert('Enlace copiado al portapapeles.');
      }).catch(err => {
        console.error('Error al copiar enlace: ', err);
      });
    },
    shareWhatsApp(page) {
      const fullUrl = `${window.location.origin}/mk/ver/${page.slug}`;
      const text = encodeURIComponent(`Hola, te compartimos nuestra promoción de ${this.$page.props.settings?.clinic_name || 'nuestra clínica'}:\n\n*${page.title}*\n\nConsulta más detalles aquí:\n${fullUrl}`);
      const whatsappUrl = `https://api.whatsapp.com/send?text=${text}`;
      window.open(whatsappUrl, '_blank');
    }
  }
};
</script>

<style scoped>
/* Checkbox sobrio con acento teal (DESIGN-SYSTEM §3). */
.cr-check {
  height: 1rem;
  width: 1rem;
  border-radius: 4px;
  accent-color: var(--primary);
  cursor: pointer;
}
</style>
