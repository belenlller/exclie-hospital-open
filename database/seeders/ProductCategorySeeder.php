<?php

namespace Database\Seeders;

use App\Models\ProductCategory;
use App\Models\ProductSubcategory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Árbol CANÓNICO de categorías y subcategorías de producto.
 *
 * Las categorías de nivel 1 son LAS MISMAS en todos los sistemas de la familia:
 * es lo que permite comparar consumos entre unidades. Las subcategorías son el
 * punto de partida y cada unidad las administra desde Catálogos.
 *
 * Esto es ESTRUCTURA, no datos de cliente: aquí no se siembra ni un solo
 * producto. El catálogo de insumos de la clínica es suyo y se captura desde la
 * pantalla; lo que este seeder garantiza es que exista dónde clasificarlo.
 *
 * Idempotente POR LÍNEA (firstOrCreate por slug): NUNCA pisa un renombre hecho
 * por la unidad, solo garantiza que el árbol exista. Correrlo diez veces deja la
 * base igual que correrlo una.
 */
class ProductCategorySeeder extends Seeder
{
    /** categoría => [is_medication, [subcategorías]] */
    private const ARBOL = [
        'Medicamento' => [true, [
            'Anestesia y sedación',
            'Analgésicos y antiinflamatorios',
            'Antiespasmódicos',
            'Antieméticos y gástricos',
            'Corticoides y antialérgicos',
            'Urgencias (carro rojo)',
            'Broncodilatadores y nebulización',
            'Antibióticos',
            'Soluciones y electrolitos',
            'Medios de contraste',
        ]],
        'Material de curación' => [false, [
            'Gasas y apósitos',
            'Vendajes y cintas',
            'Antisépticos',
            'Guantes de exploración',
            'Confort del paciente',
        ]],
        'Material quirúrgico / de procedimiento' => [false, [
            'Punción e infusión',
            'Electrocirugía',
            'Monitorización',
            'Suturas',
            'Campos y batas estériles',
            'Guantes quirúrgicos',
        ]],
        'Vía aérea y oxígeno' => [false, [
            'Cánulas y mascarillas',
            'Circuitos de anestesia',
            'Intubación',
        ]],
        'Toma de muestras y laboratorio' => [false, [
            'Tubos y contenedores',
            'Reactivos y pruebas rápidas',
        ]],
        'Protección personal' => [false, [
            'Cubrebocas y respiradores',
            'Batas no estériles',
            'Gorros y botas',
        ]],
        'Limpieza y desinfección' => [false, [
            'Detergentes enzimáticos',
            'Desinfectantes de alto nivel',
        ]],
        'Gases medicinales' => [false, [
            'CO2',
            'Oxígeno',
        ]],
        'Entrega al paciente' => [false, [
            'Medios digitales',
            'Impresos',
        ]],
        'Equipo (activo fijo)' => [false, [
            'Torres y generadores',
            'Endoscopios',
            'Imagen',
        ]],
    ];

    public function run(): void
    {
        $catSort = 0;
        $creadas = 0;

        foreach (self::ARBOL as $nombre => [$esMedicamento, $subs]) {
            $categoria = ProductCategory::firstOrCreate(
                ['slug' => Str::slug($nombre)],
                [
                    'name' => $nombre,
                    'is_medication' => $esMedicamento,
                    'sort' => $catSort += 10,
                    'active' => true,
                ],
            );
            $creadas += $categoria->wasRecentlyCreated ? 1 : 0;

            $subSort = 0;
            foreach ($subs as $sub) {
                ProductSubcategory::firstOrCreate(
                    ['product_category_id' => $categoria->id, 'slug' => Str::slug($sub)],
                    ['name' => $sub, 'sort' => $subSort += 10, 'active' => true],
                );
            }
        }

        $this->command?->info(sprintf(
            'ProductCategorySeeder: %d categorías nuevas · %d categorías / %d subcategorías en total.',
            $creadas, ProductCategory::count(), ProductSubcategory::count(),
        ));
    }
}
