<script setup>
import { computed, ref, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Dialog } from '@/Components/ui/dialog';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import { KeyRound, Plus, Save, Trash2, ShieldCheck, Users, AlertCircle } from 'lucide-vue-next';

/**
 * PERFILES DE ACCESO — «borrón y cuenta nueva» de los roles (decisión de producto, 2026-08-28).
 *
 * Aquí se arma un puesto marcando casillas: cada renglón es un apartado del sistema y cada
 * columna un verbo (ver / agregar / editar / eliminar). Lo que no se marca, no se puede — el
 * servidor responde 403, no "el menú no aparece".
 *
 * El perfil de ADMINISTRADOR no tiene casillas a propósito: lo puede todo por definición y es
 * el único rol que queda cableado. Pintarle una matriz sugeriría que se le puede recortar
 * desde aquí, y no se puede: es la llave de la casa.
 */
const props = defineProps({
  profiles: { type: Array, default: () => [] },
  viewGroups: { type: Array, default: () => [] },
  users: { type: Array, default: () => [] },
});

const CAP_LABELS = { ver: 'Ver', crear: 'Agregar', editar: 'Editar', eliminar: 'Eliminar' };

const selectedId = ref(props.profiles.find((p) => !p.is_admin)?.id ?? props.profiles[0]?.id ?? null);
const selected = computed(() => props.profiles.find((p) => p.id === selectedId.value) ?? null);

// Estado local de la matriz: "vista|capacidad" => bool. Se rehace cada vez que cambia el
// perfil elegido (y cada vez que el servidor devuelve la página tras guardar).
const matrix = ref({});
const rebuildMatrix = () => {
  const caps = selected.value?.capabilities ?? {};
  const next = {};
  props.viewGroups.forEach((g) => g.views.forEach((v) => v.caps.forEach((c) => {
    next[`${v.key}|${c}`] = caps[`${v.key}|${c}`] === true;
  })));
  matrix.value = next;
};
rebuildMatrix();
watch(() => [selectedId.value, props.profiles], rebuildMatrix, { deep: true });

const toggle = (key, cap) => {
  const composite = `${key}|${cap}`;
  const value = !matrix.value[composite];
  matrix.value = { ...matrix.value, [composite]: value };
  // Coherencia visible: agregar/editar/eliminar sin poder VER no existe (el servidor
  // aplica la misma regla). Se refleja aquí para que nadie guarde una combinación muerta.
  if (cap === 'ver' && !value) {
    ['crear', 'editar', 'eliminar'].forEach((c) => { matrix.value[`${key}|${c}`] = false; });
  }
  if (cap !== 'ver' && value) {
    matrix.value[`${key}|ver`] = true;
  }
};

const marcados = computed(() => Object.values(matrix.value).filter(Boolean).length);

const saving = ref(false);
const saveMatrix = () => {
  if (!selected.value || selected.value.is_admin) return;
  saving.value = true;
  router.put(`/perfiles/${selected.value.id}/capacidades`, { capabilities: matrix.value }, {
    preserveScroll: true,
    onFinish: () => { saving.value = false; },
  });
};

// ── Alta de perfil ────────────────────────────────────────────────────────────
const showNew = ref(false);
const newForm = useForm({ name: '', description: '' });
const createProfile = () => {
  newForm.post('/perfiles', {
    preserveScroll: true,
    onSuccess: () => { newForm.reset(); showNew.value = false; },
  });
};

// ── Datos del perfil (nombre / descripción / activo) ──────────────────────────
const showEdit = ref(false);
const editForm = useForm({ name: '', description: '', active: true });
const openEdit = () => {
  if (!selected.value) return;
  editForm.name = selected.value.name;
  editForm.description = selected.value.description ?? '';
  editForm.active = selected.value.active;
  showEdit.value = true;
};
const saveProfile = () => {
  if (!selected.value) return;
  editForm.put(`/perfiles/${selected.value.id}`, {
    preserveScroll: true,
    onSuccess: () => { showEdit.value = false; },
  });
};

const destroyProfile = () => {
  if (!selected.value || selected.value.is_system) return;
  if (!window.confirm(`¿Eliminar el perfil «${selected.value.name}»?`)) return;
  router.delete(`/perfiles/${selected.value.id}`, { preserveScroll: true });
};

// ── Asignación de personas ────────────────────────────────────────────────────
const assign = (userId, profileId) => {
  router.put(`/perfiles/usuarios/${userId}`, {
    access_profile_id: profileId === '' || profileId === null ? null : Number(profileId),
  }, { preserveScroll: true });
};

const sinPerfil = computed(() => props.users.filter((u) => !u.access_profile_id).length);
</script>

<template>
  <AppLayout>
    <div class="space-y-6 p-6">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-xl font-semibold text-foreground">
            <KeyRound class="h-5 w-5 text-muted-foreground" />
            Perfiles de acceso
          </h1>
          <p class="mt-1 text-sm text-muted-foreground">
            Un perfil es un puesto: lo que puede ver y lo que puede editar. Se arma aquí, sin programador.
          </p>
        </div>
        <Button @click="showNew = true">
          <Plus class="h-4 w-4" /> Nuevo perfil
        </Button>
      </div>

      <div v-if="sinPerfil > 0" class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
        <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" />
        <span>
          Hay {{ sinPerfil }} persona(s) sin perfil. Mientras no lo tengan, sus permisos salen del rol anterior.
        </span>
      </div>

      <div class="grid gap-6 lg:grid-cols-[280px_minmax(0,1fr)]">
        <!-- Lista de perfiles -->
        <Card>
          <CardContent class="space-y-1 p-3">
            <button
              v-for="p in profiles" :key="p.id" type="button"
              @click="selectedId = p.id"
              :class="[
                'flex w-full flex-col gap-1 rounded-md border px-3 py-2 text-left transition-colors',
                p.id === selectedId ? 'border-primary bg-primary/5' : 'border-transparent hover:bg-muted',
              ]"
            >
              <span class="flex items-center gap-2 text-sm font-medium text-foreground">
                <ShieldCheck v-if="p.is_admin" class="h-4 w-4 text-emerald-600" />
                {{ p.name }}
              </span>
              <span class="flex flex-wrap items-center gap-1">
                <Badge v-if="p.is_system" tone="neutral">Sistema</Badge>
                <Badge v-if="!p.active" tone="rose">Inactivo</Badge>
                <span class="inline-flex items-center gap-1 text-xs text-muted-foreground">
                  <Users class="h-3 w-3" />{{ p.users_count }}
                </span>
              </span>
            </button>
          </CardContent>
        </Card>

        <!-- Matriz de capacidades -->
        <Card>
          <CardContent class="space-y-4 p-4">
            <div v-if="!selected" class="text-sm text-muted-foreground">Elige un perfil.</div>

            <template v-else>
              <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                  <h2 class="text-base font-semibold text-foreground">{{ selected.name }}</h2>
                  <p class="text-sm text-muted-foreground">{{ selected.description || 'Sin descripción.' }}</p>
                </div>
                <div class="flex items-center gap-2">
                  <Button variant="secondary" @click="openEdit">Datos del perfil</Button>
                  <Button v-if="!selected.is_system" variant="secondary" @click="destroyProfile">
                    <Trash2 class="h-4 w-4" /> Eliminar
                  </Button>
                  <Button v-if="!selected.is_admin" :disabled="saving" @click="saveMatrix">
                    <Save class="h-4 w-4" /> {{ saving ? 'Guardando…' : 'Guardar capacidades' }}
                  </Button>
                </div>
              </div>

              <div v-if="selected.is_admin" class="rounded-md border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">
                El administrador lo puede todo. Es el único perfil que no se configura por capacidades:
                si se le pudiera recortar, un día la clínica se quedaría sin quién administre.
              </div>

              <template v-else>
                <p class="text-xs text-muted-foreground">{{ marcados }} capacidad(es) marcada(s).</p>

                <div v-for="group in viewGroups" :key="group.group" class="space-y-2">
                  <h3 class="text-sm font-semibold text-foreground">{{ group.group }}</h3>
                  <div class="overflow-x-auto">
                    <Table>
                      <TableHeader>
                        <TableRow>
                          <TableHead class="min-w-[220px]">Apartado</TableHead>
                          <TableHead v-for="c in ['ver', 'crear', 'editar', 'eliminar']" :key="c" class="w-24 text-center">
                            {{ CAP_LABELS[c] }}
                          </TableHead>
                        </TableRow>
                      </TableHeader>
                      <TableBody>
                        <TableRow v-for="v in group.views" :key="v.key">
                          <TableCell>
                            <span class="text-sm text-foreground">{{ v.label }}</span>
                            <Badge v-if="v.sensitive" tone="amber" class="ml-2">Sensible</Badge>
                          </TableCell>
                          <TableCell v-for="c in ['ver', 'crear', 'editar', 'eliminar']" :key="c" class="text-center">
                            <input
                              v-if="v.caps.includes(c)"
                              type="checkbox"
                              class="h-4 w-4 accent-primary"
                              :aria-label="`${CAP_LABELS[c]} ${v.label}`"
                              :checked="matrix[`${v.key}|${c}`] === true"
                              @change="toggle(v.key, c)"
                            />
                            <span v-else class="text-xs text-muted-foreground">—</span>
                          </TableCell>
                        </TableRow>
                      </TableBody>
                    </Table>
                  </div>
                </div>
              </template>
            </template>
          </CardContent>
        </Card>
      </div>

      <!-- Personas y su perfil -->
      <Card>
        <CardContent class="p-4">
          <h2 class="mb-3 text-base font-semibold text-foreground">Personas</h2>
          <div class="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Nombre</TableHead>
                  <TableHead>Correo</TableHead>
                  <TableHead>Rol anterior</TableHead>
                  <TableHead class="w-64">Perfil</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="u in users" :key="u.id">
                  <TableCell>
                    {{ u.name }}
                    <Badge v-if="!u.active" tone="neutral" class="ml-2">Inactivo</Badge>
                  </TableCell>
                  <TableCell class="text-muted-foreground">{{ u.email }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ u.role_label }}</TableCell>
                  <TableCell>
                    <Select :model-value="u.access_profile_id ?? ''" @update:model-value="assign(u.id, $event)">
                      <option value="">— Sin perfil (rol anterior) —</option>
                      <option v-for="p in profiles" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </Select>
                  </TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </div>
        </CardContent>
      </Card>
    </div>

    <!-- Alta -->
    <Dialog v-model:open="showNew" title="Nuevo perfil">
      <form class="space-y-4 p-4" @submit.prevent="createProfile">
        <div class="space-y-1">
          <Label for="np-name">Nombre del puesto</Label>
          <Input id="np-name" v-model="newForm.name" placeholder="Coordinadora de quirófano" />
          <p v-if="newForm.errors.name" class="text-xs text-destructive">{{ newForm.errors.name }}</p>
        </div>
        <div class="space-y-1">
          <Label for="np-desc">Descripción</Label>
          <Input id="np-desc" v-model="newForm.description" placeholder="Qué hace esta persona" />
        </div>
        <p class="text-xs text-muted-foreground">
          Nace sin permisos: se marcan enseguida en la matriz. Es a propósito — se decide qué abrir,
          no qué se olvidó cerrar.
        </p>
        <div class="flex justify-end gap-2">
          <Button type="button" variant="secondary" @click="showNew = false">Cancelar</Button>
          <Button type="submit" :disabled="newForm.processing">Crear perfil</Button>
        </div>
      </form>
    </Dialog>

    <!-- Datos del perfil -->
    <Dialog v-model:open="showEdit" title="Datos del perfil">
      <form class="space-y-4 p-4" @submit.prevent="saveProfile">
        <div class="space-y-1">
          <Label for="ep-name">Nombre</Label>
          <Input id="ep-name" v-model="editForm.name" />
          <p v-if="editForm.errors.name" class="text-xs text-destructive">{{ editForm.errors.name }}</p>
        </div>
        <div class="space-y-1">
          <Label for="ep-desc">Descripción</Label>
          <Input id="ep-desc" v-model="editForm.description" />
        </div>
        <label class="flex items-center gap-2 text-sm text-foreground">
          <input type="checkbox" class="h-4 w-4 accent-primary" v-model="editForm.active" />
          Perfil activo
        </label>
        <div class="flex justify-end gap-2">
          <Button type="button" variant="secondary" @click="showEdit = false">Cancelar</Button>
          <Button type="submit" :disabled="editForm.processing">Guardar</Button>
        </div>
      </form>
    </Dialog>
  </AppLayout>
</template>
