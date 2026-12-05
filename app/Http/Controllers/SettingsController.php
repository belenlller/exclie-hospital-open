<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\RoleViewSetting;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserViewOverride;
use App\Support\ViewRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;

/**
 * Zona de Configuración: datos del usuario, región y ajustes del sistema
 * (feature flags que separan RIS/LIS por instalación).
 */
class SettingsController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        // B3 (revisión 2026-11-23): mismo criterio que `authorizeAdmin()`, el gate `es-admin`
        // (con perfil, la bandera del perfil; sin perfil, el rol). La lista de usuarios con sus
        // PIN y las plantillas solo viajan a quien lo pasa.
        $isAdmin = $user->can('es-admin');

        return Inertia::render('Settings', [
            // Tarjeta Usuario
            'profile' => [
                'name' => $user->name,
                'email' => $user->email,
                'role_label' => $user->role?->label() ?? 'Personal',
            ],
            // Tarjeta Región + Configuración del Sistema (compartidas globalmente vía
            // HandleInertiaRequests; aquí van explícitas para la página).
            'region' => [
                'country' => Setting::get('country', 'MX'),
                'language' => Setting::get('language', 'es'),
            ],
            'system' => [
                'worklist_enabled' => (bool) Setting::get('worklist_enabled', true),
                'quirofano_enabled' => (bool) Setting::get('quirofano_enabled', false),
                'expediente_qx_enabled' => (bool) Setting::get('expediente_qx_enabled', false),
                'inventario_avanzado_enabled' => (bool) Setting::get('inventario_avanzado_enabled', false),
                'residente_ia_enabled' => (bool) Setting::get('residente_ia_enabled', false),
                // Personal + checador. Nace APAGADO y ningún seeder lo enciende: es la
                // única puerta al kiosco público `/checador`, y aquí hay personal real.
                'personal_enabled' => (bool) Setting::get('personal_enabled', false),
                // «Esta base ya tiene datos reales». Cierra de golpe las tres
                // facilidades de demostración: accesos rápidos del login, seeder de datos
                // ficticios y kiosco que se autocrea. Se enciende una vez y no se apaga.
                'clinic_live' => (bool) Setting::get(\App\Support\ClinicMode::AJUSTE, false),
                'firma_electronica_enabled' => (bool) Setting::get(\App\Domain\Signing\Services\SigningRollout::SETTING, false),
            ],
            // Tarjeta "App Procedimientos": perfil de tabs (Radiología / Hospitalario).
            'procedures' => [
                'proc_radiologia' => (bool) Setting::get('proc_radiologia', true),
                'proc_hospitalario' => (bool) Setting::get('proc_hospitalario', false),
            ],
            // F2 · IVA por concepto (App\Support\Iva). Lo define el contador de la clínica.
            'iva' => [
                'values' => \App\Support\Iva::all(),
                'labels' => \App\Support\Iva::LABELS,
                'rates' => \App\Support\Iva::TASAS,
            ],
            // Identidad COMERCIAL: lo que sale en el membrete de todos los impresos.
            // White label: sin default de hospital quemado — si no hay ajuste, vacío.
            'company' => [
                'name' => Setting::get('company_name', ''),
                'rfc' => Setting::get('company_rfc', ''),
                'address_ref' => Setting::get('company_address_ref', ''),
                'street' => Setting::get('company_street', ''),
                'colonia' => Setting::get('company_colonia', ''),
                'zip' => Setting::get('company_zip', ''),
                'city' => Setting::get('company_city', ''),
                'state' => Setting::get('company_state', ''),
                'phone' => Setting::get('company_phone', ''),
                'email' => Setting::get('company_email', ''),
                'license' => Setting::get('company_license', ''),
                'billing_from_email' => Setting::get('billing_from_email', ''),
                // Domicilio libre heredado: solo se muestra mientras no haya estructurado.
                'address' => Setting::get('company_address', ''),
                'logo_url' => Setting::get('company_logo_path')
                    ? Storage::disk('public')->url(Setting::get('company_logo_path'))
                    : null,
            ],
            // Vista previa del membrete tal como lo resuelve `ClinicIdentity`: la pantalla
            // muestra LO QUE SE IMPRIME, no lo que uno cree que se imprime.
            'letterhead' => (function () {
                $org = \App\Support\ClinicIdentity::current();

                return [
                    'name' => $org->name,
                    'address_lines' => $org->addressLines,
                    'phone' => $org->phone,
                    'email' => $org->email,
                    'license' => $org->license,
                ];
            })(),
            // Identidad FISCAL (emisor madre): lo que ve el SAT en el CFDI. Solo lectura
            // aquí; se edita en Config. Facturación, donde además se sube el CSD.
            'fiscal' => ($f = \App\Models\Emisor::query()->roots()->orderBy('id')->first())
                ? [
                    'name' => $f->name,
                    'rfc' => $f->rfc,
                    'razon_social' => $f->razon_social,
                    'regimen_fiscal' => $f->regimen_fiscal,
                    'codigo_postal' => $f->codigo_postal,
                    'domicilio' => trim(implode(' ', array_filter([$f->calle, $f->num_ext, $f->num_int])))
                        .($f->colonia ? ', Col. '.$f->colonia : '')
                        .($f->municipio ? ', '.$f->municipio : '')
                        .($f->estado ? ', '.$f->estado : ''),
                    // El CSD no se inventa: si no hay organización de Facturapi, no está.
                    'has_csd' => (bool) $f->facturapi_organization_id,
                ]
                : null,
            // Documentos de la empresa (CSF, cuenta bancaria, licencias, permisos).
            // Solo admin: la CSF trae RFC y domicilio fiscal, y las licencias son el papel
            // que una revisión pide primero.
            'companyDocuments' => $isAdmin
                ? \App\Models\CompanyDocument::with('uploader:id,name')
                    ->orderBy('type')->orderByDesc('id')->get()
                    ->map(fn (\App\Models\CompanyDocument $d) => [
                        'id' => $d->id,
                        'type' => $d->type,
                        'type_label' => $d->typeLabel(),
                        'name' => $d->name,
                        'original_name' => $d->original_name,
                        'size_bytes' => $d->size_bytes,
                        'issued_on' => $d->issued_on?->toDateString(),
                        'expires_on' => $d->expires_on?->toDateString(),
                        // La vigencia se resuelve en el SERVIDOR. La pantalla comparaba
                        // `expires_on` contra `new Date().toISOString()`, que es UTC: en
                        // Chihuahua (UTC−6/−7), de las 5 de la tarde en adelante el
                        // navegador ya cree que es mañana y una licencia que vence HOY
                        // aparecía vencida — o al revés, según el reloj de la máquina.
                        // Una licencia vencida es el primer hallazgo de una revisión:
                        // ese semáforo no puede depender de la computadora de quien mira.
                        'vencido' => $d->expires_on !== null && $d->expires_on->lt(now()->startOfDay()),
                        'dias_para_vencer' => $d->expires_on !== null
                            ? (int) now()->startOfDay()->diffInDays($d->expires_on->startOfDay(), false)
                            : null,
                        'notes' => $d->notes,
                        'uploaded_by' => $d->uploader?->name,
                        'uploaded_at' => $d->created_at?->toDateString(),
                    ])
                : [],
            'companyDocumentTypes' => collect(\App\Models\CompanyDocument::TYPES)
                ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            // Solo el admin puede tocar región y sistema.
            'isAdmin' => $isAdmin,
            // ── Usuarios y permisos (solo admin) ──
            'users' => $isAdmin ? User::with(['branch:id,name', 'accessProfile:id,name'])->orderBy('name')->get()->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role?->value ?? $u->role,
                'role_label' => $u->role?->label() ?? 'Personal',
                // Perfil de acceso: la fuente real de permisos desde el 2026-08-28. El rol
                // sigue viajando porque todavía hay gente sin migrar.
                'access_profile_id' => $u->access_profile_id,
                'access_profile' => $u->accessProfile?->name,
                'branch_id' => $u->branch_id,
                'branch' => $u->branch?->name,
                'pin' => $u->pin,
                'show_kpis' => (bool) $u->show_kpis,
                'active' => (bool) $u->active,
                'professional_id' => $u->professional_id,
            ]) : [],
            'branches' => $isAdmin ? Branch::orderBy('name')->get(['id', 'name']) : [],
            'roles' => collect(UserRole::cases())->map(fn ($r) => ['value' => $r->value, 'label' => $r->label()]),
            // Registro de vistas agrupado + estado actual de plantillas por rol y overrides por usuario.
            'viewGroups' => $isAdmin ? $this->viewGroups() : [],
            // Plantillas/overrides keyed por "view_key|capability".
            // Cumplimiento COFEPRIS (checklist con vigencias) — solo admin.
            'complianceItems' => $isAdmin ? \App\Models\ComplianceItem::orderBy('category')->orderBy('name')->get() : [],
            'roleViewSettings' => $isAdmin ? RoleViewSetting::all()
                ->groupBy('role')->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [$r->view_key . '|' . $r->capability => (bool) $r->enabled])) : [],
            'userViewOverrides' => $isAdmin ? UserViewOverride::all()
                ->groupBy('user_id')->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [$r->view_key . '|' . $r->capability => (bool) $r->enabled])) : [],
            // Línea base por rol y capacidad (para mostrar el valor efectivo cuando "Hereda").
            'roleBaselines' => $isAdmin ? $this->roleBaselines() : [],
        ]);
    }

    /** Vistas del registro agrupadas por su grupo, con sus capacidades soportadas. */
    private function viewGroups(): array
    {
        $groups = [];
        foreach (ViewRegistry::all() as $v) {
            // Las vistas `admin_only` (Perfiles de acceso) no se listan: no se conceden ni
            // por plantilla ni por override, así que ofrecer la casilla sería mentir.
            if (! empty($v['admin_only'])) {
                continue;
            }
            $groups[$v['group']][] = [
                'key' => $v['key'], 'label' => $v['label'],
                'feature' => $v['feature'], 'sensitive' => $v['sensitive'] ?? false,
                'caps' => ViewRegistry::capsFor($v['key']),
            ];
        }

        return collect($groups)->map(fn ($views, $group) => ['group' => $group, 'views' => $views])->values()->all();
    }

    /** Para cada rol: línea base por (vista|capacidad), sin plantilla ni override. */
    private function roleBaselines(): array
    {
        $gate = fn ($probe, $g) => $g === null || \Illuminate\Support\Facades\Gate::forUser($probe)->allows($g);
        $out = [];
        foreach (UserRole::cases() as $role) {
            $probe = new User();
            $probe->role = $role;
            $map = [];
            foreach (ViewRegistry::all() as $v) {
                if (! empty($v['admin_only'])) {
                    continue;
                }
                $verB = $gate($probe, $v['gate']);
                foreach (ViewRegistry::capsFor($v['key']) as $cap) {
                    $base = match ($cap) {
                        'ver' => $verB,
                        'crear' => $verB,
                        'editar' => $gate($probe, 'editar'),
                        'eliminar' => $gate($probe, 'eliminar'),
                        default => false,
                    };
                    // crear/editar/eliminar requieren ver.
                    $map[$v['key'] . '|' . $cap] = $cap === 'ver' ? $base : ($base && $verB);
                }
            }
            $out[$role->value] = $map;
        }

        return $out;
    }

    /**
     * Actualiza el correo del usuario en sesión.
     *
     * B4 (revisión de seguridad 2026-11-23): pide la contraseña actual, igual que el cambio de
     * contraseña. El correo es la llave de «¿Olvidaste tu contraseña?»: con una sesión abierta
     * ajena (equipo compartido, pestaña olvidada) bastaba cambiarlo para quedarse con la cuenta.
     * Las cuentas de demostración no lo cambian: su correo es el que abre su acceso rápido.
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();
        if (\App\Support\DemoOutbound::aplica($user)) {
            return back()->withErrors(['email' => 'Las cuentas de demostración no cambian su correo.']);
        }

        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'current_password' => ['required', 'current_password'],
        ], [
            'current_password.required' => 'Escriba su contraseña actual para cambiar el correo.',
            'current_password.current_password' => 'La contraseña actual no es correcta.',
        ]);

        $user->update(['email' => $data['email']]);

        \App\Models\AuditLog::create([
            'user_id' => $user->id,
            'action' => 'USER_EMAIL_CHANGED',
            'description' => 'El usuario cambió el correo de su cuenta.',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Correo actualizado.');
    }

    /** Cambio de contraseña con verificación de la actual. */
    public function updatePassword(Request $request)
    {
        $user = $request->user();
        // Revisión 2026-11-25: una cuenta de demostración es compartida (la abre cualquiera con
        // el acceso rápido) y su contraseña es aleatoria a propósito. Quien la cambiara se
        // quedaría con una llave que el resto no tiene y podría entrar por el formulario aunque
        // los accesos rápidos se cierren. `is_demo` a secas: en datos reales ni siquiera entra.
        if ($user->is_demo) {
            return back()->withErrors(['password' => 'Las cuentas de demostración no cambian su contraseña.']);
        }
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ], [
            'current_password.current_password' => 'La contraseña actual no es correcta.',
        ]);

        $user->update(['password' => $request->password]);

        return back()->with('success', 'Contraseña actualizada.');
    }

    /** Región (país e idioma) — solo admin. */
    public function updateRegion(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'country' => ['required', 'string', 'size:2'],
            'language' => ['required', 'string', 'max:5'],
        ]);

        Setting::set('country', strtoupper($data['country']));
        Setting::set('language', $data['language']);

        return back()->with('success', 'Región actualizada.');
    }

    /** Configuración del sistema (feature flags) — solo admin. */
    public function updateSystem(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'worklist_enabled' => ['required', 'boolean'],
            'quirofano_enabled' => ['required', 'boolean'],
            'expediente_qx_enabled' => ['required', 'boolean'],
            'inventario_avanzado_enabled' => ['required', 'boolean'],
            'residente_ia_enabled' => ['required', 'boolean'],
            // `sometimes`: la bandera de Personal llegó después que este formulario. Si
            // una pestaña vieja no la manda, el resto de la configuración se guarda
            // igual en vez de rechazarse entera.
            'personal_enabled' => ['sometimes', 'boolean'],
            'clinic_live' => ['sometimes', 'boolean'],
            'firma_electronica_enabled' => ['sometimes', 'boolean'],
        ]);

        // D2 (revisión 2026-11-25): declarar datos reales no tiene vuelta atrás desde aquí y cierra
        // la demo para todos; una cuenta de demostración no lo hace.
        if (($data['clinic_live'] ?? false) === true
            && ($bloqueo = \App\Support\DemoOutbound::bloqueoDeConfiguracion($request->user(), 'la declaración de datos reales'))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['clinic_live' => $bloqueo]);
        }

        // no se declara «datos reales» mientras los adjuntos vivan en el disco
        // efímero del contenedor. Se rechaza ANTES de guardar nada del formulario.
        if (($data['clinic_live'] ?? false) === true
            && ! \App\Support\ClinicMode::esReal()
            && \App\Support\ClinicMode::adjuntosEnDiscoEfimero()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'clinic_live' => 'No se puede declarar uso real: los archivos subidos se guardarían en el disco temporal del servidor y se perderían en el siguiente reinicio. Configure el almacenamiento en la nube (UPLOADS_DISK=gcs) primero.',
            ]);
        }

        Setting::set('worklist_enabled', $data['worklist_enabled']);
        Setting::set('quirofano_enabled', $data['quirofano_enabled']);
        Setting::set('expediente_qx_enabled', $data['expediente_qx_enabled']);
        Setting::set('inventario_avanzado_enabled', $data['inventario_avanzado_enabled']);
        Setting::set('residente_ia_enabled', $data['residente_ia_enabled']);
        // La compuerta de uso real sólo se ENCIENDE desde aquí. Apagarla volvería a abrir
        // las cuentas de demostración sobre una base que ya tiene pacientes, así que se
        // ignora el intento: si de verdad hay que revertirlo, es una decisión consciente
        // que se toma en la base de datos y deja huella.
        if (($data['clinic_live'] ?? false) === true) {
            Setting::set(\App\Support\ClinicMode::AJUSTE, true);
        }

        if (array_key_exists('personal_enabled', $data)) {
            Setting::set('personal_enabled', $data['personal_enabled']);
        }
        if (array_key_exists('firma_electronica_enabled', $data)) {
            Setting::set(\App\Domain\Signing\Services\SigningRollout::SETTING, $data['firma_electronica_enabled']);
        }

        return back()->with('success', 'Configuración del sistema actualizada.');
    }

    /** Perfil de la App Procedimientos (qué tabs se muestran) — solo admin. */
    public function updateProcedures(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'proc_radiologia' => ['required', 'boolean'],
            'proc_hospitalario' => ['required', 'boolean'],
        ]);

        Setting::set('proc_radiologia', $data['proc_radiologia']);
        Setting::set('proc_hospitalario', $data['proc_hospitalario']);

        return back()->with('success', 'Configuración de App Procedimientos actualizada.');
    }

    /**
     * Datos de la empresa (identidad COMERCIAL) — solo admin.
     *
     * Esto es lo que sale en el membrete de TODOS los impresos vía `ClinicIdentity`.
     * Hasta el 28-ago-2026 esta pantalla escribía ajustes que ningún impreso leía: el
     * administrador corregía el domicilio y los documentos seguían saliendo con el que
     * sembró el seeder. El domicilio se captura por PARTES porque en papel se lee por
     * renglones y porque el interior («local 1») en texto libre se pierde.
     */
    public function updateCompany(Request $request)
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'rfc' => ['nullable', 'string', 'max:13'],
            'address_ref' => ['nullable', 'string', 'max:255'],
            'street' => ['nullable', 'string', 'max:255'],
            'colonia' => ['nullable', 'string', 'max:255'],
            'zip' => ['nullable', 'string', 'max:10'],
            'city' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'license' => ['nullable', 'string', 'max:60'],
            'billing_from_email' => ['nullable', 'email', 'max:255'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ]);

        $keys = [
            'company_name' => 'name',
            'company_rfc' => 'rfc',
            'company_address_ref' => 'address_ref',
            'company_street' => 'street',
            'company_colonia' => 'colonia',
            'company_zip' => 'zip',
            'company_city' => 'city',
            'company_state' => 'state',
            'company_phone' => 'phone',
            'company_email' => 'email',
            'company_license' => 'license',
            // Correo de salida de facturación (§3): configurable, nunca quemado.
            'billing_from_email' => 'billing_from_email',
        ];
        foreach ($keys as $setting => $field) {
            Setting::set($setting, trim((string) ($data[$field] ?? '')));
        }

        // El texto libre viejo deja de mandar en cuanto hay domicilio estructurado; si
        // sobrevive, `ClinicIdentity` lo seguiría prefiriendo y el cambio no se vería.
        if (trim((string) ($data['street'] ?? '')) !== '') {
            Setting::set('company_address', '');
        }

        if ($request->hasFile('logo')) {
            Setting::set('company_logo_path', $request->file('logo')->store('company', 'public'));
        }

        return back()->with('success', 'Datos de la empresa actualizados.');
    }

    /**
     * F2 · IVA POR CONCEPTO — solo admin. Lo define el CONTADOR de la clínica: aquí solo se
     * captura. Afecta lo que se cargue o cobre DESPUÉS del cambio; la cuenta ya cargada guarda su
     * tasa (snapshot) y los cobros hechos no se tocan. Solo tasas válidas del IVA (0, 8, 16 %).
     */
    public function updateIva(Request $request)
    {
        $this->authorizeAdmin($request);
        $rule = ['required', 'numeric', \Illuminate\Validation\Rule::in(array_map(fn ($t) => (string) $t, \App\Support\Iva::TASAS))];
        $data = $request->validate(collect(\App\Support\Iva::DEFAULTS)->map(fn () => $rule)->all(), [
            'in' => 'Tasa no válida: 0 %, 8 % o 16 %.',
        ]);

        $antes = \App\Support\Iva::all();
        foreach ($data as $key => $value) {
            Setting::set($key, round((float) $value, 4));
        }

        \App\Models\AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => 'SETTINGS_IVA',
            'description' => 'Tasas de IVA por concepto actualizadas',
            'old_values' => $antes,
            'new_values' => \App\Support\Iva::all(),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return back()->with('success', 'Tasas de IVA actualizadas.');
    }

    /**
     * Carga de un documento de la empresa (CSF, cuenta bancaria, licencia, permiso).
     * Va al disco PRIVADO: la constancia de situación fiscal trae RFC y domicilio fiscal
     * y no tiene por qué quedar servible por URL pública como el logo.
     */
    public function storeDocument(Request $request)
    {
        $this->authorizeAdmin($request);
        // D2: constancia fiscal, cuenta bancaria y licencias pueden ser reales; la demo no las sube, baja ni borra.
        if ($bloqueo = \App\Support\DemoOutbound::bloqueoDeConfiguracion($request->user(), 'los documentos de la empresa')) {
            return back()->withErrors(['document' => $bloqueo]);
        }
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(\App\Models\CompanyDocument::TYPES))],
            'name' => ['required', 'string', 'max:255'],
            'file' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg,webp,xml', 'max:10240'],
            'issued_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date', 'after_or_equal:issued_on'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $file = $request->file('file');
        $path = $file->store('company-documents', $this->uploadsDisk());

        \App\Models\CompanyDocument::create([
            'type' => $data['type'],
            'name' => $data['name'],
            'file_path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime' => $file->getClientMimeType(),
            'size_bytes' => $file->getSize(),
            'issued_on' => $data['issued_on'] ?? null,
            'expires_on' => $data['expires_on'] ?? null,
            'notes' => $data['notes'] ?? null,
            'uploaded_by' => $request->user()?->id,
        ]);

        return back()->with('success', 'Documento cargado.');
    }

    /** Descarga de un documento de la empresa — solo admin. */
    public function downloadDocument(Request $request, \App\Models\CompanyDocument $document)
    {
        $this->authorizeAdmin($request);
        // D2: constancia fiscal, cuenta bancaria y licencias pueden ser reales; la demo no las sube, baja ni borra.
        if ($bloqueo = \App\Support\DemoOutbound::bloqueoDeConfiguracion($request->user(), 'los documentos de la empresa')) {
            abort(403, $bloqueo);
        }

        $disk = Storage::disk($this->uploadsDisk());
        abort_unless($disk->exists($document->file_path), 404);

        return $disk->download($document->file_path, $document->original_name ?: $document->name);
    }

    /** Baja de un documento de la empresa — solo admin. El archivo se borra con la fila. */
    public function destroyDocument(Request $request, \App\Models\CompanyDocument $document)
    {
        $this->authorizeAdmin($request);
        // D2: constancia fiscal, cuenta bancaria y licencias pueden ser reales; la demo no las sube, baja ni borra.
        if ($bloqueo = \App\Support\DemoOutbound::bloqueoDeConfiguracion($request->user(), 'los documentos de la empresa')) {
            return back()->withErrors(['document' => $bloqueo]);
        }

        Storage::disk($this->uploadsDisk())->delete($document->file_path);
        $document->delete();

        return back()->with('success', 'Documento eliminado.');
    }

    /** Disco privado de subidas (el mismo que usan los PDF/XML de facturación). */
    private function uploadsDisk(): string
    {
        return (string) config('filesystems.uploads_disk', 'local');
    }

    /** Alta/edición de usuario — solo admin (movido de Catálogos). */
    public function storeUser(Request $request)
    {
        $this->authorizeAdmin($request);
        if ($bloqueo = \App\Support\DemoOutbound::bloqueoDeCuentas($request->user(), $request->input('id'), $request->filled('password'), (string) $request->input('email'))) {
            return back()->withErrors(['email' => $bloqueo]);
        }
        $request->validate([
            'id' => 'nullable|exists:users,id',
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,' . $request->id,
            'password' => $request->id ? 'nullable|string|min:6' : 'required|string|min:6',
            'role' => ['required', \Illuminate\Validation\Rule::enum(UserRole::class)],
            // Perfil de acceso. Opcional para no romper el alta existente: quien no lo manda
            // deja a la persona en el camino de compatibilidad por rol.
            'access_profile_id' => ['nullable', \Illuminate\Validation\Rule::exists('access_profiles', 'id')],
            'branch_id' => 'nullable|exists:branches,id',
            'show_kpis' => 'required|boolean',
            'active' => 'required|boolean',
            'professional_id' => 'nullable|string|max:50',
            'signature' => 'nullable|image|mimes:png,jpg,jpeg|max:2048',
        ]);

        DB::transaction(function () use ($request) {
            $data = [
                'name' => $request->name,
                'email' => $request->email,
                'role' => $request->role,
                'branch_id' => $request->branch_id,
                'show_kpis' => $request->show_kpis,
                'active' => $request->active,
                'professional_id' => $request->professional_id,
            ];
            if ($request->has('access_profile_id')) {
                $data['access_profile_id'] = $request->access_profile_id ?: null;
            }
            // la firma va al disco de uploads (GCS en Cloud Run), no al efímero 'public'.
            if ($request->hasFile('signature')) {
                $data['signature_path'] = $request->file('signature')->store('signatures', config('filesystems.uploads_disk'));
            }
            if ($request->filled('password')) {
                $data['password'] = Hash::make($request->password);
            }
            if (! $request->id) {
                do {
                    $pin = str_pad((string) rand(0, 9999), 4, '0', STR_PAD_LEFT);
                } while (User::where('pin', $pin)->exists());
                $data['pin'] = $pin;
            }
            User::updateOrCreate(['id' => $request->id], $data);
        });

        return back()->with('success', 'Usuario guardado exitosamente.');
    }

    /** Guarda los OVERRIDES de vistas de un usuario (3 estados por vista). */
    public function saveUserPermissions(Request $request, int $userId)
    {
        $this->authorizeAdmin($request);
        $user = User::findOrFail($userId);
        if ($bloqueo = \App\Support\DemoOutbound::bloqueoDeCuentas($request->user(), $user->id, false)) {
            return back()->withErrors(['overrides' => $bloqueo]);
        }

        // overrides: { view_key: 'inherit' | 'on' | 'off' }
        $data = $request->validate(['overrides' => 'present|array']);

        DB::transaction(function () use ($user, $data) {
            foreach ($data['overrides'] as $composite => $state) {
                [$key, $cap] = array_pad(explode('|', $composite, 2), 2, 'ver');
                if (! ViewRegistry::exists($key) || ! in_array($cap, ViewRegistry::capsFor($key), true)) {
                    continue;
                }
                if ($state === 'inherit') {
                    UserViewOverride::where('user_id', $user->id)->where('view_key', $key)->where('capability', $cap)->delete();
                } elseif (in_array($state, ['on', 'off'], true)) {
                    UserViewOverride::updateOrCreate(
                        ['user_id' => $user->id, 'view_key' => $key, 'capability' => $cap],
                        ['enabled' => $state === 'on'],
                    );
                }
            }
        });

        // Los borrados de arriba son de query builder (no disparan eventos de modelo), así
        // que el memo de permisos se tira a mano: si no, lo que el admin acaba de apagar
        // seguiría encendido para el resto de ESTA petición.
        \App\Support\ViewAccess::flush();

        return back()->with('success', "Permisos de {$user->name} actualizados.");
    }

    /** Guarda la PLANTILLA de vistas de un rol (default que heredan sus usuarios). */
    public function saveRolePermissions(Request $request)
    {
        $this->authorizeAdmin($request);
        // D2 (revisión 2026-11-25): la plantilla de un rol la heredan TODAS sus cuentas, reales incluidas.
        if ($bloqueo = \App\Support\DemoOutbound::bloqueoDeConfiguracion($request->user(), 'las plantillas de permisos por rol')) {
            return back()->withErrors(['settings' => $bloqueo]);
        }
        $data = $request->validate([
            'role' => 'required|integer',
            'settings' => 'present|array', // { view_key: 'default' | 'on' | 'off' }
        ]);

        DB::transaction(function () use ($data) {
            foreach ($data['settings'] as $composite => $state) {
                [$key, $cap] = array_pad(explode('|', $composite, 2), 2, 'ver');
                if (! ViewRegistry::exists($key) || ! in_array($cap, ViewRegistry::capsFor($key), true)) {
                    continue;
                }
                if ($state === 'default') {
                    RoleViewSetting::where('role', $data['role'])->where('view_key', $key)->where('capability', $cap)->delete();
                } elseif (in_array($state, ['on', 'off'], true)) {
                    RoleViewSetting::updateOrCreate(
                        ['role' => $data['role'], 'view_key' => $key, 'capability' => $cap],
                        ['enabled' => $state === 'on'],
                    );
                }
            }
        });

        \App\Support\ViewAccess::flush();

        return back()->with('success', 'Plantilla del rol actualizada.');
    }

    /**
     * Administrador = gate `es-admin`, igual que Perfiles de acceso y Catálogos › Usuarios.
     *
     * B3 (revisión 2026-11-23, port de la clínica `ad1cccf`): aquí se comparaba `role === 1`.
     * Desde el 28-ago el PERFIL manda y asignar un perfil no cambia el rol: una cuenta sembrada
     * como Administrador y movida después a un puesto (Admisión, Enfermería) seguía creando
     * usuarios, cambiando permisos y plantillas y encendiendo módulos; y una cuenta con perfil
     * de administrador y otro rol no podía administrar.
     */
    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->can('es-admin'), 403);
    }
}
