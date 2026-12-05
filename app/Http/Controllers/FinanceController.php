<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\IncomeEntry;
use App\Models\ExpenseEntry;
use App\Models\Branch;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class FinanceController extends Controller
{
    /**
     * Display listings of all financial items.
     */
    public function index(Request $request): Response
    {
        $user = Auth::user();
        
        // Filters
        $startDate = $request->input('start_date', Carbon::now()->startOfMonth()->toDateString());
        $endDate = $request->input('end_date', Carbon::now()->endOfMonth()->toDateString());
        // Scoping por unidad (fuente única): casado a su unidad si no ve todas.
        $branchId = $user->scopedBranch($request->input('branch_id'));

        // Bank Accounts
        $bankAccounts = BankAccount::orderBy('alias')->get();

        // Income query
        // El paciente del ingreso va por el pago → sus estudios → paciente
        // (payments NO tiene patient_id; el vínculo es vía el pivote payment_study).
        //
        // Revisión 2026-11-25 (F1): la pantalla pinta el NOMBRE de la paciente y quién registró
        // el asiento; antes viajaban al navegador el expediente entero de cada paciente (CURP,
        // domicilio, teléfono, correo, nacimiento), el pago y el procedimiento completos y la
        // cuenta de cada usuario. Ahora solo las columnas que se pintan.
        $incomeQuery = IncomeEntry::with([
            'branch:id,name', 'user:id,name',
            'payment:id', 'payment.studies:studies.id,studies.patient_id',
            'payment.studies.patient:id,first_name,paternal_last_name',
        ])
            ->whereDate('entry_date', '>=', $startDate)
            ->whereDate('entry_date', '<=', $endDate);

        // Expense query
        $expenseQuery = ExpenseEntry::with(['branch:id,name', 'user:id,name'])
            ->whereDate('entry_date', '>=', $startDate)
            ->whereDate('entry_date', '<=', $endDate);

        if ($branchId) {
            $incomeQuery->where('branch_id', $branchId);
            $expenseQuery->where('branch_id', $branchId);
        }

        $incomeEntries = $incomeQuery->orderBy('entry_date', 'desc')->get();
        $expenseEntries = $expenseQuery->orderBy('entry_date', 'desc')->get();
        // `full_name` y `age` son atributos agregados del modelo: `age` saldría null y
        // `full_name` repetiría el nombre. Se apagan para que viaje solo lo seleccionado.
        $incomeEntries->each(fn (IncomeEntry $e) => $e->payment?->studies->each(
            fn ($s) => $s->patient?->setAppends([]),
        ));

        // Summaries
        $totalIncome = (float) $incomeEntries->sum('amount');
        $totalExpense = (float) $expenseEntries->sum('amount');
        $netBalance = $totalIncome - $totalExpense;

        $branches = Branch::all();

        return Inertia::render('Finances', [
            'bankAccounts' => $bankAccounts,
            'incomeEntries' => $incomeEntries,
            'expenseEntries' => $expenseEntries,
            'branches' => $branches,
            'kpis' => [
                'total_income' => $totalIncome,
                'total_expense' => $totalExpense,
                'net_balance' => $netBalance,
            ],
            'filters' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
                'branch_id' => $branchId ? (int)$branchId : null,
            ]
        ]);
    }

    /**
     * Store or update a bank account.
     */
    public function storeBankAccount(Request $request)
    {
        $request->validate([
            'id' => 'nullable|exists:bank_accounts,id',
            'alias' => 'required|string|max:255',
            'bank_name' => 'required|string|max:255',
            'account_number' => 'required|string|max:50',
            'clabe' => 'nullable|string|max:50',
            'estimated_balance' => 'required|numeric',
            'active' => 'required|boolean',
        ]);

        $user = Auth::user();
        // F2 (revisión 2026-11-25): administrador = gate `es-admin` (perfil, o rol si no tiene
        // perfil), como Configuración desde B3. Con `role !== ADMIN` una cuenta sembrada como
        // administrador y movida a otro puesto seguía dando de alta cuentas bancarias.
        abort_unless($user->can('es-admin'), 403, 'No autorizado.');

        $antes = $request->id ? BankAccount::find($request->id) : null;
        $cuenta = BankAccount::updateOrCreate(
            ['id' => $request->id],
            [
                'alias' => $request->alias,
                'bank_name' => $request->bank_name,
                'account_number' => $request->account_number,
                'clabe' => $request->clabe,
                'estimated_balance' => (float) $request->estimated_balance,
                'active' => $request->active,
            ]
        );

        // F3: dar de alta o cambiar la cuenta a la que se deposita no dejaba rastro. En la
        // bitácora no se escriben números completos: banco, alias y los últimos 4 dígitos.
        $resumen = fn (?BankAccount $c) => $c ? [
            'alias' => $c->alias,
            'bank_name' => $c->bank_name,
            'account_number' => '…'.substr((string) $c->account_number, -4),
            'clabe' => $c->clabe ? '…'.substr((string) $c->clabe, -4) : null,
            'estimated_balance' => (float) $c->estimated_balance,
            'active' => (bool) $c->active,
        ] : null;
        AuditLog::create([
            'user_id' => $user->id,
            'action' => $antes ? 'FINANCE_BANK_ACCOUNT_UPDATE' : 'FINANCE_BANK_ACCOUNT_CREATE',
            'description' => ($antes ? 'Cuenta bancaria modificada: ' : 'Cuenta bancaria dada de alta: ')
                .$cuenta->alias.' ('.$cuenta->bank_name.' …'.substr((string) $cuenta->account_number, -4).')',
            'model_type' => BankAccount::class,
            'model_id' => $cuenta->id,
            'old_values' => $resumen($antes),
            'new_values' => $resumen($cuenta),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Cuenta bancaria guardada exitosamente.');
    }

    /**
     * Códigos enteros de income_entries.type / expense_entries.type.
     *
     * Las columnas son INT (heredan los códigos del legacy: Ingresos.TIPO 3 =
     * cobro POS de estudio; Egresos.TIPO 1 = gasto general, 2 = honorarios,
     * 4 = cheque en BackfillExpensesSeeder). Finances.vue manda categorías como
     * string; aquí se mapean a su código entero. Los códigos 5+ son nuevos de
     * el RIS de origen y no chocan con los reservados 1-4.
     */
    private const INCOME_TYPE_CODES = [
        'manual_adjustment' => 1, // Ajuste manual / caja (legacy Ingresos.TIPO 1)
        'capital' => 5,           // Inyección de capital
        'reimbursement' => 6,     // Reembolso
    ];

    private const EXPENSE_TYPE_CODES = [
        'materials' => 1,    // Compra de insumos (legacy Egresos.TIPO 1 = gasto general)
        'fees' => 2,         // Honorarios médicos (legacy Egresos.TIPO 2)
        'petty_cash' => 5,   // Caja chica
        'services' => 6,     // Servicios (luz, agua, internet)
        'rent' => 7,         // Renta
        'maintenance' => 8,  // Mantenimiento de equipos
    ];

    /**
     * Create manual income or expense entries.
     */
    public function storeEntry(Request $request)
    {
        $request->validate([
            'mode' => 'required|in:income,expense',
            'amount' => 'required|numeric|min:0.01',
            'concept' => 'required|string|max:500',
            'branch_id' => 'required|exists:branches,id',
            'entry_date' => 'required|date',
        ]);

        // La columna `type` es INT: validar contra el catálogo del modo
        // correspondiente y traducir la categoría string de la UI a su código.
        $typeCodes = $request->mode === 'income'
            ? self::INCOME_TYPE_CODES
            : self::EXPENSE_TYPE_CODES;

        $request->validate([
            'type' => 'required|string|in:' . implode(',', array_keys($typeCodes)),
        ]);

        $typeCode = $typeCodes[$request->type];

        $user = Auth::user();

        // Revisión de seguridad: crear dinero (ingreso/egreso manual) exige ADMIN, igual que
        // storeBankAccount(). ver-finanzas incluye ADMINISTRATIVO y CAPTURISTA — que NO
        // deben poder inyectar asientos financieros. Defensa en profundidad sobre el gate.
        // F2 (revisión 2026-11-25): administrador por el gate `es-admin`, no por `role`.
        abort_unless($user->can('es-admin'), 403, 'No autorizado.');

        if ($request->mode === 'income') {
            $entry = IncomeEntry::create([
                'branch_id' => $request->branch_id,
                'user_id' => $user->id,
                'amount' => (float) $request->amount,
                'concept' => $request->concept,
                'type' => $typeCode,
                'entry_date' => Carbon::parse($request->entry_date),
            ]);
        } else {
            $entry = ExpenseEntry::create([
                'branch_id' => $request->branch_id,
                'user_id' => $user->id,
                'amount' => (float) $request->amount,
                'concept' => $request->concept,
                'type' => $typeCode,
                'entry_date' => Carbon::parse($request->entry_date),
            ]);
        }

        // Bitácora append-only: todo asiento manual deja rastro de quién/cuánto/por qué.
        AuditLog::create([
            'user_id' => $user->id,
            'action' => $request->mode === 'income' ? 'FINANCE_INCOME_CREATE' : 'FINANCE_EXPENSE_CREATE',
            'description' => sprintf(
                'Asiento %s manual #%d: $%.2f (%s) — %s',
                $request->mode === 'income' ? 'de ingreso' : 'de egreso',
                $entry->id,
                (float) $request->amount,
                $request->type,
                $request->concept
            ),
            'model_type' => $entry::class,
            'model_id' => $entry->id,
            'new_values' => [
                'branch_id' => $request->branch_id,
                'amount' => (float) $request->amount,
                'type' => $typeCode,
                'concept' => $request->concept,
                'entry_date' => Carbon::parse($request->entry_date)->toDateString(),
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->back()->with('success', 'Registro financiero añadido exitosamente.');
    }
}
