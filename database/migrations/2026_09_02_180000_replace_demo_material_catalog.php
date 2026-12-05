<?php

use Illuminate\Database\Migrations\Migration;

/**
 * RETIRA EL CATÁLOGO DE INSUMOS DE DEMOSTRACIÓN.
 *
 * La clínica entregó su catálogo real el 2026-09-02 (403 insumos, el catálogo de insumos de la clínica)
 * con la instrucción de sustituir el que traía el sistema. Los seis que había eran de
 * demostración, sembrados para que las pantallas de Inventarios no nacieran vacías.
 *
 * ── POR QUÉ POR NOMBRE EXACTO Y NO «TODO LO QUE NO ESTÉ EN EL NUEVO» ────────────────────
 * Una regla del tipo «borra lo que no venga en la lista» borraría también lo que la clínica
 * capture a mano mañana, y lo haría en cada arranque. Se nombran los seis, se borran esos, y
 * la migración no vuelve a correr.
 *
 * ── LAS DEPENDENCIAS ────────────────────────────────────────────────────────────────────
 * Cuatro tablas apuntan a `materials` con RESTRICT y bloquean el borrado: la receta de
 * insumos por servicio (BOM), los consumos registrados en procedimientos, los renglones de
 * órdenes de compra y el libro de controlados. Se limpian sólo las filas de ESTOS seis
 * materiales, en orden.
 *
 * ⚠️ SI HUBIERA UN CONSUMO REAL, NO SE BORRA. Un consumo es parte del expediente de una
 * paciente y de lo que se le cobró. Por eso la migración se detiene si el sistema ya está
 * declarado en uso real (`clinic_live`): en ese caso los seis se DESACTIVAN en vez de
 * borrarse — dejan de ofrecerse y el histórico sigue cuadrando.
 *
 * NEUTRALIZADA en este despliegue (sync con el HIS base 2026-10-20): la sustitución responde a
 * que OTRA clínica entregó su catálogo real. Aquí el hospital no ha entregado el suyo y los
 * insumos de demostración sostienen los consumos de los episodios demo; borrarlos se llevaría
 * esos consumos. Cuando el hospital entregue su catálogo, se hace una migración propia.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Sin efecto aquí: ver la nota de neutralización arriba.
    }

    public function down(): void
    {
        // No se reviven insumos de demostración: el catálogo bueno es el de la clínica.
    }
};
