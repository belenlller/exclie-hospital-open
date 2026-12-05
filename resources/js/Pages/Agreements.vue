<script setup>
import { computed, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Handshake, Search } from 'lucide-vue-next';

const props = defineProps({
  convenios: { type: Array, default: () => [] },
});

const busqueda = ref('');

const filtrados = computed(() => {
  const q = busqueda.value.trim().toLowerCase();
  if (!q) return props.convenios;
  return props.convenios.filter((c) =>
    [c.name, c.entity_type_label, c.agreement_type_label, c.contact_name]
      .filter(Boolean)
      .some((campo) => String(campo).toLowerCase().includes(q)));
});
</script>

<template>
  <Head title="Convenios" />
  <AppLayout title="Convenios">
    <div class="mx-auto w-full max-w-5xl space-y-4 p-4">
      <Card>
        <CardHeader>
          <CardTitle class="flex items-center gap-2">
            <Handshake class="h-5 w-5 text-primary" />
            Convenios y dependencias
          </CardTitle>
          <!-- Se dice en pantalla que es consulta: quien llega buscando editar sabe adónde ir
               en vez de suponer que el sistema está fallando. -->
          <p class="text-sm text-muted-foreground">
            Con quién tiene convenio la clínica y de qué tipo. Esta pantalla es de
            <strong>consulta</strong>: para dar de alta o corregir un convenio, se hace en
            Catálogos y lo hace el administrador.
          </p>
        </CardHeader>

        <CardContent class="space-y-4">
          <div class="relative w-full sm:max-w-xs">
            <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <Input v-model="busqueda" class="pl-9" placeholder="Buscar convenio…" />
          </div>

          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Dependencia o aseguradora</TableHead>
                <TableHead>Tipo de paciente</TableHead>
                <TableHead>Tipo de convenio</TableHead>
                <TableHead>Contacto</TableHead>
                <TableHead class="text-right">Estado</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              <TableRow v-for="c in filtrados" :key="c.id">
                <TableCell class="font-medium">{{ c.name }}</TableCell>
                <TableCell>{{ c.entity_type_label || '—' }}</TableCell>
                <TableCell>{{ c.agreement_type_label || 'Sin capturar' }}</TableCell>
                <TableCell>
                  <span v-if="c.contact_name">{{ c.contact_name }}</span>
                  <span v-else class="text-muted-foreground">—</span>
                  <div v-if="c.phone" class="text-xs text-muted-foreground">{{ c.phone }}</div>
                </TableCell>
                <TableCell class="text-right">
                  <Badge :variant="c.active && c.vigente ? 'success' : 'secondary'">
                    {{ c.active ? (c.vigente ? 'Vigente' : 'Fuera de vigencia') : 'Inactivo' }}
                  </Badge>
                </TableCell>
              </TableRow>
              <TableRow v-if="!filtrados.length">
                <TableCell colspan="5" class="py-8 text-center text-muted-foreground">
                  {{ busqueda ? 'Ningún convenio coincide con la búsqueda.' : 'Todavía no hay convenios capturados.' }}
                </TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
