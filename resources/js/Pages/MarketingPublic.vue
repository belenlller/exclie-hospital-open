<template>
  <Head :title="page.title" />
  <!-- Landing pública de campaña (standalone, fondo slate sobrio). -->
  <div class="app-shell font-sans flex min-h-screen flex-col items-center bg-slate-900 px-4 py-12">
    <div class="w-full max-w-2xl cr-rise">
      <Card class="overflow-hidden">
        <!-- Cabecera -->
        <div class="border-b border-border bg-slate-900 px-6 py-8 sm:px-8">
          <div class="mb-6 flex items-center gap-3">
            <div class="flex h-12 w-12 items-center justify-center rounded-lg bg-teal-600/15 ring-1 ring-teal-500/30">
              <Building2 class="h-6 w-6 text-teal-400" />
            </div>
            <div class="leading-tight">
              <p class="text-xs font-medium uppercase tracking-wide text-white">{{ clinica }}</p>
            </div>
          </div>

          <h1 class="text-2xl font-semibold text-white sm:text-3xl">{{ page.title }}</h1>

          <div class="mt-3 flex items-center gap-1.5 text-sm text-slate-400">
            <CalendarCheck class="h-4 w-4 text-teal-400" />
            <span>Publicado el {{ formatDate(page.created_at) }}</span>
          </div>
        </div>

        <!-- Contenido -->
        <CardContent class="p-6 sm:p-8">
          <div class="whitespace-pre-wrap text-base leading-relaxed text-foreground">{{ page.content }}</div>

          <div class="my-6 h-px bg-border"></div>

          <!-- Llamada a la acción -->
          <div v-if="whatsapp" class="flex flex-col items-center gap-4 rounded-lg border border-border bg-muted px-6 py-5 text-center sm:flex-row sm:justify-between sm:text-left">
            <div>
              <h3 class="text-base font-semibold text-foreground">¿Le interesa esta promoción?</h3>
              <p class="mt-0.5 text-sm text-muted-foreground">Agende su cita hoy mismo de manera fácil y rápida.</p>
            </div>
            <Button as="button" class="shrink-0 bg-emerald-600 hover:bg-emerald-700" @click="contactWhatsApp">
              <MessageCircle class="h-4 w-4" />
              Agendar por WhatsApp
            </Button>
          </div>
        </CardContent>

        <!-- Footer -->
        <footer class="border-t border-border bg-slate-900 py-6 text-center">
          <p class="text-xs font-semibold text-white">{{ clinica }}</p>
          <p class="mt-1 text-xs text-slate-500">
            © 2026 Todos los derechos reservados. Cumplimiento de LFPDPPP y NOM-004-SSA3.
          </p>
        </footer>
      </Card>
    </div>
  </div>
</template>

<script>
import { Head } from '@inertiajs/vue3';
import { Building2, CalendarCheck, MessageCircle } from 'lucide-vue-next';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';

export default {
  components: { Head, Building2, CalendarCheck, MessageCircle, Card, CardContent, Button },
  props: {
    page: Object,
    // Marca blanca: nombre y WhatsApp de la clínica vienen de sus datos, no de este archivo.
    clinica: { type: String, default: '' },
    whatsapp: { type: String, default: null },
  },
  methods: {
    formatDate(dateStr) {
      if (!dateStr) return '';
      const date = new Date(dateStr);
      return date.toLocaleDateString('es-MX', {
        day: '2-digit',
        month: 'long',
        year: 'numeric'
      });
    },
    contactWhatsApp() {
      const text = encodeURIComponent(`Hola, vi la promoción "${this.page.title}" en su sitio web y me gustaría obtener más información para agendar mi cita.`);
      const whatsappUrl = `https://api.whatsapp.com/send?phone=${this.whatsapp}&text=${text}`;
      window.open(whatsappUrl, '_blank');
    }
  }
};
</script>
