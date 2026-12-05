<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El circuito de compra completo que pide §3 del documento de la clínica:
 *
 *   borrador → por autorizar → autorizada → enviada → recibida   (o cancelada)
 *
 * Lo que existía era `borrador → enviada → recibida`: almacén podía mandar una
 * orden al proveedor sin que nadie la autorizara y sin cotización previa. El
 * documento es explícito en lo contrario («almacén la envía a autorizar, con
 * cotización previa; ya autorizada se envía al proveedor»), y ese es justo el
 * control que separa un almacén de una tarjeta de crédito compartida.
 *
 * Tres piezas nuevas:
 *   · columnas de rastro en `purchase_orders` — quién autorizó, cuándo, a qué
 *     correo se mandó y desde cuál. Sin el «a quién» no hay reclamación posible.
 *   · `purchase_quotes` — las cotizaciones del proveedor. Son el REQUISITO para
 *     mandar a autorizar: autorizar sin precio a la vista es firmar en blanco.
 *   · `supplier_invoices` — la factura del proveedor LIGADA A SU ORDEN, con
 *     estatus pendiente/pagada, que es de donde sale el reporte de facturas de
 *     compra por proveedor y la programación de pagos.
 *
 * Todo aditivo: ninguna orden existente cambia de estado ni de total.
 */
return new class extends Migration
{
    /** Columnas simples (sin FK) que esta migración agrega a purchase_orders. */
    private const COLUMNAS_OC = ['auto_generated', 'authorized_at', 'sent_at', 'sent_to', 'sent_from', 'send_error'];

    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            // Orden generada por el mínimo de existencias, no capturada a mano.
            // Se marca para poder auditar cuánto compra el sistema solo.
            if (! Schema::hasColumn('purchase_orders', 'auto_generated')) {
                $table->boolean('auto_generated')->default(false)->after('status');
            }
            if (! Schema::hasColumn('purchase_orders', 'authorized_by')) {
                $table->foreignId('authorized_by')->nullable()->after('created_by')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('purchase_orders', 'authorized_at')) {
                $table->dateTime('authorized_at')->nullable()->after('authorized_by');
            }
            if (! Schema::hasColumn('purchase_orders', 'sent_by')) {
                $table->foreignId('sent_by')->nullable()->after('authorized_at')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('purchase_orders', 'sent_at')) {
                $table->dateTime('sent_at')->nullable()->after('sent_by');
            }
            if (! Schema::hasColumn('purchase_orders', 'sent_to')) {
                $table->string('sent_to', 255)->nullable()->after('sent_at');
            }
            // El correo de SALIDA (almacen@hospital-demo.test) se guarda con la
            // orden, no solo en configuración: si mañana cambia, las órdenes ya
            // enviadas tienen que seguir diciendo desde dónde salieron.
            if (! Schema::hasColumn('purchase_orders', 'sent_from')) {
                $table->string('sent_from', 255)->nullable()->after('sent_to');
            }
            if (! Schema::hasColumn('purchase_orders', 'send_error')) {
                $table->string('send_error', 255)->nullable()->after('sent_from');
            }
        });

        if (! Schema::hasTable('purchase_quotes')) {
            Schema::create('purchase_quotes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
                $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
                $table->string('folio', 60)->nullable();      // el número que trae la cotización
                $table->date('quote_date')->nullable();
                $table->date('valid_until')->nullable();
                $table->decimal('amount', 12, 2)->default(0);
                $table->string('file_path', 255)->nullable(); // PDF/imagen que mandó el proveedor
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['purchase_order_id', 'supplier_id']);
            });
        }

        if (! Schema::hasTable('supplier_invoices')) {
            Schema::create('supplier_invoices', function (Blueprint $table) {
                $table->id();
                $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
                // Nullable: llega alguna factura sin orden (compra de mostrador),
                // y esa no se puede perder solo por no tener OC que la explique.
                $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
                $table->string('invoice_number', 60);
                $table->date('invoice_date');
                $table->date('due_date')->nullable();
                $table->decimal('amount', 12, 2)->default(0);
                $table->string('status', 20)->default('pendiente'); // pendiente / pagada
                $table->dateTime('paid_at')->nullable();
                $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('payment_reference', 100)->nullable();
                $table->string('file_path', 255)->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['supplier_id', 'status']);
                // La misma factura del mismo proveedor no se captura dos veces:
                // es la puerta por la que se paga dos veces lo mismo.
                $table->unique(['supplier_id', 'invoice_number']);
            });
        }
    }

    public function down(): void
    {
        // Primero las tablas hijas (se llevan sus FK), después las columnas de
        // purchase_orders. Al revés, SQLite deja referencias colgando.
        Schema::dropIfExists('supplier_invoices');
        Schema::dropIfExists('purchase_quotes');

        Schema::table('purchase_orders', function (Blueprint $table) {
            foreach (['authorized_by', 'sent_by'] as $fk) {
                if (Schema::hasColumn('purchase_orders', $fk)) {
                    $table->dropConstrainedForeignId($fk);
                }
            }
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $presentes = array_values(array_filter(
                self::COLUMNAS_OC,
                fn (string $c) => Schema::hasColumn('purchase_orders', $c),
            ));
            if ($presentes !== []) {
                $table->dropColumn($presentes);
            }
        });
    }
};
