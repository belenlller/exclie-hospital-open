<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PROVEEDORES Y CONVENIOS (§3 de la spec de la clínica).
 *
 * Qué faltaba y por qué duele:
 *
 *  1. `suppliers` tenía nombre, teléfono y RFC. Con eso NO se paga: para pagarle a un
 *     proveedor hace falta banco, titular y CLABE, y hoy ese dato vive en el WhatsApp de
 *     alguien. Una transferencia a una CLABE copiada de un chat no se recupera.
 *  2. «Qué insumos o medicamentos vende cada proveedor» no existía como relación. Sólo
 *     había `materials.supplier_id`, que responde a la pregunta CONTRARIA (quién me surte
 *     ESTE producto) y sólo admite UNO: un insumo con dos proveedores no se podía
 *     cotizar. Por eso la relación nueva es N:N y no se toca la vieja, que la usa
 *     Inventarios para el texto libre del proveedor.
 *  3. Los convenios se clasificaban por TIPO DE PACIENTE (`payers.category`:
 *     particular/convenio/aseguradora), que es lo que necesita la hoja quirúrgica. El
 *     documento pide otra cosa: CON QUIÉN (empresa, hospital, laboratorio) y DE QUÉ TIPO
 *     es el convenio. Son dos ejes distintos; meterlos en la misma columna obligaba a
 *     elegir cuál se pierde.
 *
 * Aditiva y con guardas: todas las columnas nuevas son nullable o traen default, así que
 * las filas que ya existen quedan válidas sin backfill. `down()` suelta primero la FK y
 * los índices, y hasta después las columnas — al revés SQLite deja el índice huérfano.
 *
 * Los datos bancarios NO se siembran con nada inventado: `bank_is_demo` existe para que
 * un dato de demostración se pueda MARCAR, y la pantalla lo grite antes de que alguien
 * programe un pago contra él.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── 1. Proveedor: facturación y banco ────────────────────────────────
        if (Schema::hasTable('suppliers')) {
            Schema::table('suppliers', function (Blueprint $table) {
                if (! Schema::hasColumn('suppliers', 'legal_name')) {
                    // Razón social: casi nunca es igual al nombre comercial con el que se
                    // le llama por teléfono, y la factura llega a nombre de la razón social.
                    $table->string('legal_name')->nullable()->after('name');
                }
                if (! Schema::hasColumn('suppliers', 'tax_regime')) {
                    $table->string('tax_regime', 120)->nullable()->after('rfc');
                }
                if (! Schema::hasColumn('suppliers', 'billing_email')) {
                    $table->string('billing_email')->nullable()->after('tax_regime');
                }
                if (! Schema::hasColumn('suppliers', 'billing_address')) {
                    $table->string('billing_address')->nullable()->after('billing_email');
                }
                if (! Schema::hasColumn('suppliers', 'billing_zip')) {
                    $table->string('billing_zip', 10)->nullable()->after('billing_address');
                }
                if (! Schema::hasColumn('suppliers', 'payment_terms_days')) {
                    // Días de crédito pactados: es lo que convierte una factura recibida en
                    // una fecha de pago, en vez de en un pendiente sin dueño.
                    $table->unsignedSmallInteger('payment_terms_days')->nullable()->after('billing_zip');
                }
                if (! Schema::hasColumn('suppliers', 'bank_name')) {
                    $table->string('bank_name', 120)->nullable()->after('payment_terms_days');
                }
                if (! Schema::hasColumn('suppliers', 'bank_account_holder')) {
                    $table->string('bank_account_holder')->nullable()->after('bank_name');
                }
                if (! Schema::hasColumn('suppliers', 'bank_account')) {
                    $table->string('bank_account', 30)->nullable()->after('bank_account_holder');
                }
                if (! Schema::hasColumn('suppliers', 'bank_clabe')) {
                    $table->string('bank_clabe', 18)->nullable()->after('bank_account');
                }
                if (! Schema::hasColumn('suppliers', 'bank_reference')) {
                    $table->string('bank_reference', 60)->nullable()->after('bank_clabe');
                }
                if (! Schema::hasColumn('suppliers', 'bank_is_demo')) {
                    // Bandera de honestidad: un dato bancario de relleno tiene que poder
                    // distinguirse del de verdad, o alguien acabará transfiriendo a él.
                    $table->boolean('bank_is_demo')->default(false)->after('bank_reference');
                }
                if (! Schema::hasColumn('suppliers', 'bank_updated_at')) {
                    $table->timestamp('bank_updated_at')->nullable()->after('bank_is_demo');
                }
            });

            // La FK va en su propia pasada: en SQLite agregar una columna con
            // `constrained()` dentro del mismo Blueprint que otras trece es donde se
            // rompe. El usuario puede darse de baja; el rastro de quién capturó la
            // cuenta no se va con él (nullOnDelete).
            if (! Schema::hasColumn('suppliers', 'bank_updated_by')) {
                Schema::table('suppliers', function (Blueprint $table) {
                    $table->foreignId('bank_updated_by')->nullable()->after('bank_updated_at')
                        ->constrained('users')->nullOnDelete();
                });
            }
        }

        // ── 2. Qué vende cada proveedor (N:N contra el catálogo de productos) ──
        if (! Schema::hasTable('supplier_materials')) {
            Schema::create('supplier_materials', function (Blueprint $table) {
                $table->id();
                $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
                $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
                // Clave con la que el PROVEEDOR llama al producto: es la que va en la orden
                // de compra y la que él busca cuando le hablan por teléfono.
                $table->string('supplier_sku', 60)->nullable();
                $table->decimal('last_price', 12, 2)->nullable();
                $table->string('currency', 3)->default('MXN');
                $table->unsignedSmallInteger('lead_time_days')->nullable();
                // Proveedor preferente para ese producto: a quién se le pide primero
                // cuando la reposición automática detecta el faltante.
                $table->boolean('preferred')->default(false);
                $table->boolean('active')->default(true);
                $table->string('notes')->nullable();
                $table->timestamps();

                // Un proveedor no vende dos veces el mismo producto: la unicidad es la
                // que hace que «agregar» sea idempotente en vez de duplicar renglones.
                $table->unique(['supplier_id', 'material_id']);
                // Consulta inversa: quién surte este producto, el preferente primero.
                $table->index(['material_id', 'preferred']);
            });
        }

        // ── 3. Convenios: con quién y de qué tipo ────────────────────────────
        if (Schema::hasTable('payers')) {
            Schema::table('payers', function (Blueprint $table) {
                if (! Schema::hasColumn('payers', 'entity_type')) {
                    // Empresa / hospital / laboratorio / aseguradora / dependencia / otro.
                    // Texto con default y no enum: la próxima clínica tendrá un tipo de
                    // contraparte que aquí no está, y un enum obliga a migrar.
                    $table->string('entity_type', 30)->default('otro')->after('category');
                }
                if (! Schema::hasColumn('payers', 'agreement_type')) {
                    $table->string('agreement_type', 40)->nullable()->after('entity_type');
                }
                if (! Schema::hasColumn('payers', 'contact_name')) {
                    $table->string('contact_name')->nullable()->after('agreement_type');
                }
                if (! Schema::hasColumn('payers', 'phone')) {
                    $table->string('phone', 50)->nullable()->after('contact_name');
                }
                if (! Schema::hasColumn('payers', 'email')) {
                    $table->string('email')->nullable()->after('phone');
                }
                if (! Schema::hasColumn('payers', 'agreement_start')) {
                    $table->date('agreement_start')->nullable()->after('email');
                }
                if (! Schema::hasColumn('payers', 'agreement_end')) {
                    // Un convenio vencido que sigue facturando tarifa preferente es
                    // dinero regalado; sin fecha de fin nadie se entera.
                    $table->date('agreement_end')->nullable()->after('agreement_start');
                }
                if (! Schema::hasColumn('payers', 'notes')) {
                    $table->text('notes')->nullable()->after('agreement_end');
                }
            });

            // Índice de la consulta de la pantalla: convenios vigentes por tipo de
            // contraparte. Va después de que la columna exista, obviamente.
            if (Schema::hasColumn('payers', 'entity_type') && ! $this->tieneIndice('payers', 'payers_entity_type_active_index')) {
                Schema::table('payers', function (Blueprint $table) {
                    $table->index(['entity_type', 'active'], 'payers_entity_type_active_index');
                });
            }
        }
    }

    public function down(): void
    {
        // Primero el índice; si se cae la columna antes, SQLite deja basura.
        if (Schema::hasTable('payers') && $this->tieneIndice('payers', 'payers_entity_type_active_index')) {
            Schema::table('payers', function (Blueprint $table) {
                $table->dropIndex('payers_entity_type_active_index');
            });
        }

        if (Schema::hasTable('payers')) {
            $columnas = array_values(array_filter([
                'entity_type', 'agreement_type', 'contact_name', 'phone', 'email',
                'agreement_start', 'agreement_end', 'notes',
            ], fn ($c) => Schema::hasColumn('payers', $c)));

            if ($columnas !== []) {
                Schema::table('payers', function (Blueprint $table) use ($columnas) {
                    $table->dropColumn($columnas);
                });
            }
        }

        Schema::dropIfExists('supplier_materials');

        if (Schema::hasTable('suppliers')) {
            // La FK antes que la columna: `dropConstrainedForeignId` suelta la
            // restricción y luego la columna, en ese orden.
            if (Schema::hasColumn('suppliers', 'bank_updated_by')) {
                Schema::table('suppliers', function (Blueprint $table) {
                    $table->dropConstrainedForeignId('bank_updated_by');
                });
            }

            $columnas = array_values(array_filter([
                'legal_name', 'tax_regime', 'billing_email', 'billing_address', 'billing_zip',
                'payment_terms_days', 'bank_name', 'bank_account_holder', 'bank_account',
                'bank_clabe', 'bank_reference', 'bank_is_demo', 'bank_updated_at',
            ], fn ($c) => Schema::hasColumn('suppliers', $c)));

            if ($columnas !== []) {
                Schema::table('suppliers', function (Blueprint $table) use ($columnas) {
                    $table->dropColumn($columnas);
                });
            }
        }
    }

    /** ¿La tabla ya tiene ese índice? (evita re-crearlo en un up() reejecutado). */
    private function tieneIndice(string $tabla, string $indice): bool
    {
        try {
            return array_key_exists(
                $indice,
                Schema::getConnection()->getSchemaBuilder()->getIndexes($tabla)
                    ? collect(Schema::getConnection()->getSchemaBuilder()->getIndexes($tabla))
                        ->keyBy('name')->all()
                    : []
            );
        } catch (\Throwable) {
            return false;
        }
    }
};
