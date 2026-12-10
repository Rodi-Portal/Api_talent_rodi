<?php
namespace App\Http\Controllers\Comunicacion;

use App\Http\Controllers\Controller;
use App\Models\Auth\AdministradorAuth;
use App\Models\Comunicacion\ChecadorMapping;
use App\Services\Asistencia\AsistenciaServicio;
use App\Services\Asistencia\ImportacionChecadasSegura;
use App\Services\Asistencia\ImportacionArchivoConfirmado;
use App\Services\Asistencia\DetectorArchivoChecadas;
use App\Services\Asistencia\ConciliarEmpleadosChecador;
use App\Services\Auth\AdminClientScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ChecadorController extends Controller
{
    public function __construct(
        private AdminClientScopeService $clientScope
    ) {}
    /** ========================= MAPPINGS ========================= */
    public function indexMappings(Request $req)
    {
        $administrator = $this->administrator($req);
        $portalId      = (int) $administrator->id_portal;

        $requestedClient = $req->query(
            'id_cliente',
            $req->query('sucursal_id')
        );

        $sucursalId = $this->authorizedOptionalClient(
            $administrator,
            $requestedClient
        );

        $query = ChecadorMapping::portal($portalId);

        if ($sucursalId !== null) {
            $query->where('sucursal_id', $sucursalId);
        } else {
            $permittedClientIds =
            $this->clientScope->permittedClientIds(
                $administrator
            );

            $query->where(function ($scope) use (
                $permittedClientIds
            ) {
                $scope->whereNull('sucursal_id')
                    ->orWhereIn(
                        'sucursal_id',
                        $permittedClientIds
                    );
            });
        }
        $items = $query
            ->orderByDesc('activo')
            ->orderByDesc('id')
            ->get();

        return response()->json($items);
    }

    public function storeMapping(Request $req)
    {
        $administrator = $this->administrator($req);

        $req->merge([
            'id_portal' => (int) $administrator->id_portal,
        ]);
        $data = $req->validate([
            'id_portal'           => 'required|integer',
            'id_cliente'          => 'nullable|integer',
            'nombre'              => 'required|string|max:120',
            'headers_fingerprint' => 'nullable|string|max:255',
            'config_json'         => 'required',
        ]);
        $sucursalId = $this->authorizedOptionalClient(
            $administrator,
            $data['id_cliente'] ?? null
        );
        if (is_string($data['config_json'])) {
            $data['config_json'] = json_decode($data['config_json'], true);
        }

        $row = ChecadorMapping::create([
            'portal_id'           => (int) $administrator->id_portal,
            'sucursal_id'         => $sucursalId,
            'nombre'              => $data['nombre'],
            'headers_fingerprint' => $data['headers_fingerprint'] ?? null,
            'config_json'         => $data['config_json'],
            'activo'              => 1,
        ]);

        return response()->json(['ok' => true, 'id' => $row->id]);
    }

    /** Analizar el original, sin guardar checadas ni mapeos. */
    public function analizarImportacion(Request $req)
    {
        $administrator = $this->administrator($req);
        $req->validate(['id_cliente'=>'required|integer|min:1','file'=>'required|file|max:10240|mimes:xls,xlsx,csv,txt']);
        $cliente=$this->authorizedOptionalClient($administrator,$req->input('id_cliente'));
        $portal=(int)$administrator->id_portal;
        $file=$req->file('file');
        try {
            $archivo=app(DetectorArchivoChecadas::class)->leer($file->getRealPath(),$file->getClientOriginalExtension());
            $conciliado=app(ConciliarEmpleadosChecador::class)->consultar($archivo,$portal,$cliente);
            $plan=ImportacionArchivoConfirmado::preparar($conciliado);
        } catch (\DomainException $e) {
            return response()->json(['ok'=>false,'msg'=>$e->getMessage()],422);
        } catch (\PhpOffice\PhpSpreadsheet\Reader\Exception $e) {
            return response()->json(['ok'=>false,'msg'=>'No se pudo leer el archivo de asistencia.'],422);
        }
        $vence=time()+1800;
        $firma=ImportacionArchivoConfirmado::firma((string)config('app.key'),hash_file('sha256',$file->getRealPath()),$portal,$cliente,(int)$administrator->id,$vence,$conciliado);
        return response()->json([
            'ok'=>true,'solo_lectura'=>true,'formato'=>$archivo['formato'],
            'fila_encabezados'=>$archivo['fila_encabezados'],'columnas'=>$archivo['columnas'],
            'periodo'=>$archivo['periodo'],'periodo_movimientos'=>$archivo['periodo_movimientos'],
            'resumen'=>$archivo['resumen']+$conciliado['resumen']+['movimientos_importables'=>count($plan['movimientos']),'conflictos_archivo'=>$plan['conflictos_archivo']],
            'empleados'=>array_slice($conciliado['empleados'],0,500),
            'empleados_truncados'=>count($conciliado['empleados'])>500,
            'muestra_movimientos'=>array_slice($plan['movimientos'],0,50),
            'avisos'=>ImportacionArchivoConfirmado::avisosConEstado($archivo['avisos'],$plan,null,$conciliado),'conflictos_archivo'=>$plan['revisiones'],
            'detalle_identidades'=>ImportacionArchivoConfirmado::detalleIdentidades($conciliado),
            'firma'=>$firma,'vence'=>$vence,
        ]);
    }

    /** Confirmar el mismo archivo. No se acepta CSV reconstruido ni IDs enviados por Vue. */
    public function import(Request $req)
    {
        $administrator=$this->administrator($req);
        $req->validate(['id_cliente'=>'required|integer|min:1','file'=>'required|file|max:10240|mimes:xls,xlsx,csv,txt',
            'firma'=>'required|string|size:64','vence'=>'required|integer','confirmado'=>'required|accepted']);
        $cliente=$this->authorizedOptionalClient($administrator,$req->input('id_cliente'));
        $portal=(int)$administrator->id_portal;
        $file=$req->file('file');
        try {
            $archivo=app(DetectorArchivoChecadas::class)->leer($file->getRealPath(),$file->getClientOriginalExtension());
            $sha=hash_file('sha256',$file->getRealPath());
            return DB::connection('portal_main')->transaction(function()use($archivo,$sha,$portal,$cliente,$administrator,$req,$file){
                $conciliado=app(ConciliarEmpleadosChecador::class)->consultar($archivo,$portal,$cliente,true);
                if(!ImportacionArchivoConfirmado::verificar((string)config('app.key'),$sha,$portal,$cliente,(int)$administrator->id,(int)$req->input('vence'),$conciliado,$req->input('firma'),time())) {
                    return response()->json(['ok'=>false,'codigo'=>'VISTA_PREVIA_CAMBIO','msg'=>'El archivo, las identidades o la vigencia de la vista previa cambiaron. Analice nuevamente.'],409);
                }
                $plan=ImportacionArchivoConfirmado::preparar($conciliado);
                if(!$plan['movimientos']) return response()->json(['ok'=>false,'msg'=>'No hay movimientos validados para importar.'],422);
                $resultado=app(ImportacionArchivoConfirmado::class)->guardar(app(ImportacionChecadasSegura::class),'portal_main',$portal,$cliente,$plan,$this->originFromFile($file),ImportacionArchivoConfirmado::referenciasAvisos($archivo['avisos']));
                $resultado['avisos']=ImportacionArchivoConfirmado::avisosConEstado($archivo['avisos'],$plan,$resultado['estadosAvisos'],$conciliado);
                unset($resultado['estadosAvisos']);
                $resultado['stats'] += ['movimientos_no_vinculados'=>$conciliado['resumen']['movimientos_no_vinculados'],'movimientos_pendientes'=>$archivo['resumen']['movimientos_pendientes'],'filas_revision'=>$archivo['resumen']['filas_revision'],'faltas_declaradas'=>$archivo['resumen']['faltas_declaradas']];
                return response()->json(['ok'=>true,'evaluacion_automatica'=>false]+$resultado,200);
            });
        } catch (\DomainException $e) {
            return response()->json(['ok'=>false,'msg'=>$e->getMessage()],422);
        } catch (\PhpOffice\PhpSpreadsheet\Reader\Exception $e) {
            return response()->json(['ok'=>false,'msg'=>'No se pudo leer el archivo de asistencia.'],422);
        }
    }
    private function administrator(
        Request $request
    ): AdministradorAuth {
        $administrator = $request->user('sanctum');

        if (! $administrator instanceof AdministradorAuth) {
            throw new AuthorizationException(
                'La sesión administrativa no es válida.'
            );
        }

        return $administrator;
    }

    private function authorizedOptionalClient(
        AdministradorAuth $administrator,
        mixed $clientId
    ): ?int {
        if ($clientId === null || $clientId === '') {
            return null;
        }

        $authorized = $this->clientScope
            ->authorizeRequestedClients(
                $administrator,
                [(int) $clientId]
            );

        return $authorized[0];
    }
    /** ========================= HELPERS ========================= */

    /** Lee config_json soportando string, array o archivo (Blob) */
    private function parseConfigFromRequest(Request $req): array
    {
        $rawInput = $req->input('config_json');
        if (! $rawInput && $req->hasFile('config_json')) {
            try { $rawInput = file_get_contents($req->file('config_json')->getRealPath());} catch (\Throwable $e) {$rawInput = null;}
        }
        if (is_array($rawInput)) {
            $raw = $rawInput;
        } elseif (is_string($rawInput)) {
            $raw = json_decode($rawInput, true);
        } else {
            $raw = null;
        }
        if (is_array($raw) && array_key_exists('map', $raw) && is_array($raw['map'])) {
            return $raw['map']; // venía { map: {...} }
        }
        return is_array($raw) ? $raw : [];
    }

    /** Normalización de NOMBRE para indexar/buscar: minúsculas, sin acentos y espacios colapsados */
    private function normalizeName(string $s): string
    {
        $s = trim(mb_strtolower($s));
        if (class_exists('\Normalizer')) {
            $s = \Normalizer::normalize($s, \Normalizer::FORM_D);
            $s = preg_replace('/\p{Mn}+/u', '', $s);
        } else {
            $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
        }
        $s = preg_replace('/\s+/u', ' ', $s);
        return $s;
    }

    /** Normaliza clave de tipo (quita acentos, espacios, signos) */
    private function normalizeTypeKey(string $s): string
    {
        $s = $this->normalizeName($s);
        $s = preg_replace('/[^a-z0-9]+/u', '', $s);
        return $s;
    }

    /** Map de tipo tolerante (match exacto, case-insensitive, y normalizado) */
    private function mapTypeTolerant(?string $raw, array $dict): ?string
    {
        $raw = (string) ($raw ?? '');
        if ($raw === '') {
            return null;
        }

        // match exacto
        if (array_key_exists($raw, $dict)) {
            return $dict[$raw];
        }

        // normalizado
        $needle = $this->n($raw);
        foreach ($dict as $k => $v) {
            if ($this->n((string) $k) === $needle) {
                return $v;
            }

        }

        // heurística simple: "entrada"/"salida"
        if (str_contains($needle, 'entrada')) {
            return 'entrada';
        }

        if (str_contains($needle, 'salida')) {
            return 'salida';
        }

        return null;
    }

    /** Construye índices de empleados: por id_empleado (TRIM) y por nombre completo */
/** Precarga empleados de la sucursal para resolver rápido por id_empleado o por nombre completo. */
// Normaliza texto (minúsculas, sin acentos, espacios colapsados)
    private function n(string $s): string
    {
        $s = trim(mb_strtolower($s));
        if (class_exists('\Normalizer')) {
            $s = \Normalizer::normalize($s, \Normalizer::FORM_D);
            $s = preg_replace('/\p{Mn}+/u', '', $s);
        } else {
            $s2 = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if ($s2 !== false) {
                $s = $s2;
            }

        }
        return preg_replace('/\s+/u', ' ', $s);
    }

// Carga una sola vez los empleados de la sucursal y arma 2 mapas:
//  byKey[ id_empleado_trim ] = empleado
//  byName[ nombre_normalizado ] = empleado
    private function buildEmployeeIndexes(string $conn, int $portalId, int $sucursalId): array
    {
        $rows = DB::connection($conn)->table('empleados')
            ->select('id', 'id_empleado', 'nombre', 'paterno', 'materno')
            ->where('id_portal', $portalId)
            ->where('id_cliente', $sucursalId)
            ->get();

        $byKey  = []; // id_empleado -> id
        $byName = []; // nombre normalizado -> id

        foreach ($rows as $e) {
            $id  = (int) $e->id;
            $key = trim((string) ($e->id_empleado ?? ''));
            if ($key !== '') {
                $byKey[$key] = $id;
            }

            $nombre  = trim((string) ($e->nombre ?? ''));
            $paterno = trim((string) ($e->paterno ?? ''));
            $materno = trim((string) ($e->materno ?? ''));

            // 👇 ignora placeholders
            if ($materno === '.' || $materno === '-' || $materno === '_') {
                $materno = '';
            }

            // guarda dos variantes: con y sin materno
            $full = trim("$nombre $paterno $materno");
            $two  = trim("$nombre $paterno");

            if ($full !== '') {
                $byName[$this->normalizeName($full)] = $id;
            }

            if ($two !== '') {
                $byName[$this->normalizeName($two)] = $id;
            }

        }

        return [$byKey, $byName];
    }

    private function normalizeText(string $s): string
    {
        $s = trim(mb_strtolower($s));
        if (class_exists('\Normalizer')) {
            $s = \Normalizer::normalize($s, \Normalizer::FORM_D);
            $s = preg_replace('/\p{Mn}+/u', '', $s);
        } else {
            $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
        }
        return preg_replace('/\s+/u', ' ', $s);
    }

    /** Hint compacto para logs */
    private function whyHint(array $row, array $cfg)
    {
        return [
            'emp_col'  => $cfg['employee_key']['col'] ?? null,
            'emp_val'  => ($cfg['employee_key']['col'] ?? null) ? ($row[$cfg['employee_key']['col']] ?? null) : null,
            'name_col' => $cfg['employee_name']['col'] ?? null,
            'name_val' => ($cfg['employee_name']['col'] ?? null) ? ($row[$cfg['employee_name']['col']] ?? null) : null,
            'dt_mode'  => $cfg['datetime']['mode'] ?? null,
            'dt_val'   => $this->whyRawDatetime($row, $cfg),
            'type_col' => $cfg['type']['col'] ?? null,
            'type_val' => ($cfg['type']['col'] ?? null) ? ($row[$cfg['type']['col']] ?? null) : null,
        ];
    }

    /** Validación de muestra: acepta EK o Nombre + fecha/hora */
    private function validatePreviewAcceptingName(array $sample, array $cfg, array $empByName): array
    {
        if (! $sample) {
            return [false, 'Archivo vacío'];
        }

        $ok    = 0;
        $total = 0;
        $fails = [];
        foreach ($sample as $row) {
            $n = $this->normalizeRow($row, $cfg);
            $total++;

            $hasEmp = (trim((string) ($n['employee_key'] ?? '')) !== '');
            if (! $hasEmp) {
                $nameCol = $cfg['employee_name']['col'] ?? null;
                $nameVal = $nameCol ? trim((string) ($row[$nameCol] ?? '')) : '';
                if ($nameVal !== '') {
                    $hasEmp = isset($empByName[$this->normalizeName($nameVal)]);
                }
            }

            if ($hasEmp && ($n['datetime'] ?? '') !== '') {
                $ok++;
            } elseif (count($fails) < 10) {
                $fails[] = [
                    'name'     => ($cfg['employee_name']['col'] ?? null) ? ($row[$cfg['employee_name']['col']] ?? null) : null,
                    'fechaRaw' => $this->whyRawDatetime($row, $cfg),
                ];
            }
        }

        $rate = $ok / max(1, $total);
        if ($rate < 0.7) {
            $lines = array_map(function ($f) {
                $name = $f['name'] ?: '(sin nombre)';
                $val  = is_scalar($f['fechaRaw']) ? (string) $f['fechaRaw'] : json_encode($f['fechaRaw']);
                return "• {$name} | fecha=\"{$val}\"";
            }, $fails);
            $msg = "Sin vista previa\nAjusta columnas, formatos o sucursal.\n\nDiagnóstico:\n\n"
            . "Filas OK: {$ok}/{$total}\nEjemplos (máx " . count($lines) . "):\n\n"
            . implode("\n", $lines);
            return [false, $msg];
        }
        return [true, null];
    }

    /** ---------- Normalización fila (back en espejo del front) ---------- */
    private function normalizeRow(array $row, array $cfg): array
    {
        // ID empleado
        $ekCol       = $cfg['employee_key']['col'] ?? null;
        $employeeKey = $ekCol ? trim((string) ($row[$ekCol] ?? '')) : '';

        // Fecha/hora
        $mode      = $cfg['datetime']['mode'] ?? 'single';
        $offset    = (int) ($cfg['datetime']['offsetMinutes'] ?? 0);
        $excelBase = $cfg['datetime']['excelBase'] ?? '1900';
        $dtStr     = '';

        if ($mode === 'single') {
            $col = $cfg['datetime']['col'] ?? null;
            $fmt = $cfg['datetime']['format'] ?? 'Y-m-d H:i:s';
            $raw = (string) ($row[$col] ?? '');

            // Si es numérico → serial Excel
            if ($raw !== '' && is_numeric($raw)) {
                $dtStr = $this->fromExcelSerialToYmdHms($raw, $excelBase);
            }
            if ($dtStr === '') {
                $dtStr = $this->parseDateTimeTolerant($raw, $fmt, $excelBase);
            }
        } elseif ($mode === 'split') {
            $dcol = $cfg['datetime']['dateCol'] ?? null;
            $tcol = $cfg['datetime']['timeCol'] ?? null;
            $dfmt = $cfg['datetime']['dateFmt'] ?? 'Y-m-d';
            $tfmt = $cfg['datetime']['timeFmt'] ?? 'H:i:s';
            $d    = $this->parseDate($row[$dcol] ?? '', $dfmt);
            $t    = $this->parseTime($row[$tcol] ?? '', $tfmt);
            if ($d && $t) {
                $dtStr = $d . ' ' . $t;
            }

        } elseif ($mode === 'excel_serial') {
            $scol  = $cfg['datetime']['serialCol'] ?? null;
            $dtStr = $this->fromExcelSerialToYmdHms($row[$scol] ?? null, $excelBase);
        }

        if ($dtStr && $offset !== 0) {
            $dtStr = $this->applyOffset($dtStr, $offset);
        }

        // Tipo (tolerante)
        $type    = null;
        $typeRaw = null;
        if (! empty($cfg['type']['col'])) {
            $typeRaw = trim((string) ($row[$cfg['type']['col']] ?? ''));
            $dict    = $cfg['type']['dict'] ?? [];
            $type    = $this->mapTypeTolerant($typeRaw, $dict);
        }

        // Dispositivo (opcional)
        $device = ! empty($cfg['device']['col']) ? trim((string) ($row[$cfg['device']['col']] ?? '')) : '';

        return [
            'employee_key' => $employeeKey,
            'datetime'     => $dtStr,
            'type'         => $type ?: null,
            'type_raw'     => $typeRaw ?: null,
            'device'       => $device ?: null,
            'raw'          => $row,
        ];
    }

    /** ---------- Parser tolerante (AM/PM español + serial si aplica) ---------- */
    private function normalizeAmPm(string $s): string
    {
        // "02:31:56 p. m." -> "02:31:56 PM"
        $s = preg_replace('/\s*a\.?\s*m\.?/iu', ' AM', $s);
        $s = preg_replace('/\s*p\.?\s*m\.?/iu', ' PM', $s);
        return trim($s);
    }

    private function parseDateTimeTolerant(string $val, string $fmt, string $excelBase = '1900'): string
    {
        $val = trim($val);
        if ($val === '') {
            return '';
        }

        if (is_numeric($val)) {
            return $this->fromExcelSerialToYmdHms((float) $val, $excelBase);
        }

        $v  = $this->normalizeAmPm($val);
        $ts = \DateTime::createFromFormat($fmt, $v);
        if ($ts instanceof \DateTime) {
            return $ts->format('Y-m-d H:i:s');
        }

        $fallbacks = [
            'Y-m-d H:i:s', 'Y-m-d H:i',
            'd/m/Y H:i:s', 'd/m/Y H:i',
            'm/d/Y H:i:s', 'm/d/Y H:i',
            'd/m/Y h:i:s A', 'd/m/Y h:i A',
            'm/d/Y h:i:s A', 'm/d/Y h:i A',
            'Y-m-d\TH:i:s', 'Y-m-d\TH:i',
        ];
        foreach ($fallbacks as $f) {
            $ts = \DateTime::createFromFormat($f, $v);
            if ($ts instanceof \DateTime) {
                return $ts->format('Y-m-d H:i:s');
            }

        }
        $t = strtotime($v);
        return $t !== false ? date('Y-m-d H:i:s', $t) : '';
    }

    private function parseDate($val, string $fmt): string
    {
        $val = is_scalar($val) ? (string) $val : '';
        $ts  = \DateTime::createFromFormat($fmt, $val);
        if ($ts instanceof \DateTime) {
            return $ts->format('Y-m-d');
        }

        $t = strtotime($this->normalizeAmPm($val));
        return $t !== false ? date('Y-m-d', $t) : '';
    }

    private function parseTime($val, string $fmt): string
    {
        $val = is_scalar($val) ? (string) $val : '';
        $ts  = \DateTime::createFromFormat($fmt, $this->normalizeAmPm($val));
        if ($ts instanceof \DateTime) {
            return $ts->format('H:i:s');
        }

        $t = strtotime($this->normalizeAmPm($val));
        return $t !== false ? date('H:i:s', $t) : '';
    }

    private function phpFormat(string $fmt): string
    {return $fmt;}

    /** Lectura CSV/XLSX → filas asociativas */
    private function readFileToRows($file): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (in_array($ext, ['xlsx', 'xls'])) {
            $spreadsheet = IOFactory::load($file->getPathname());
            $ws          = $spreadsheet->getSheet(0);
            return $this->sheetToAssoc($ws);
        }

        $rows = [];
        if (($h = fopen($file->getPathname(), 'r')) !== false) {
            $firstLine = fgets($h);
            rewind($h);
            $delim   = $this->guessDelimiter((string) $firstLine);
            $headers = null;
            while (($data = fgetcsv($h, 0, $delim)) !== false) {
                if ($headers === null) {$headers = $this->cleanHeaders($data);
                    continue;}
                $rows[] = @array_combine($headers, $data) ?: [];
            }
            fclose($h);
        }
        return $rows;
    }

    private function sheetToAssoc(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $ws): array
    {
        $rows = $ws->toArray(null, true, true, true);
        if (count($rows) < 2) {
            return [];
        }

        $headers = $this->cleanHeaders(array_values($rows[1]));
        $out     = [];
        for ($r = 2; $r <= count($rows); $r++) {
            $row = $rows[$r];if (! $row) {
                continue;
            }

            $assoc = [];
            $i     = 0;
            foreach ($row as $col => $val) {
                $hdr         = $headers[$i] ?? ('Col' . $i);
                $assoc[$hdr] = $val;
                $i++;
            }
            $out[] = $assoc;
        }
        return $out;
    }

    private function guessDelimiter(string $firstLine): string
    {
        $candidates = [",", "\t", ";", "|"];
        $best       = ",";
        $max        = -1;
        foreach ($candidates as $d) {
            $count = substr_count($firstLine, $d);
            if ($count > $max) {$max = $count;
                $best                           = $d;}
        }
        return $best;
    }
    /** Devuelve "excel" o "csv" según la extensión del archivo subido. */
    private function originFromFile($file): string
    {
        try { $ext = strtolower($file->getClientOriginalExtension() ?: '');} catch (\Throwable $e) {$ext = '';}
        return in_array($ext, ['xlsx', 'xls'], true) ? 'excel' : 'csv';
    }

    private function mapTipoYClase(?string $normType, ?string $rawType): array
    {
        $norm = (string) ($normType ?? '');
        $raw  = $this->n((string) $rawType);

        $looksMeal = str_contains($raw, 'lunch') || str_contains($raw, 'comida') || str_contains($raw, 'meal') || str_contains($raw, 'almuerzo');

        switch ($norm) {
            case 'entrada':return ['in', 'work'];
            case 'salida':return ['out', 'work'];
            case 'descanso_entrada':return ['out', $looksMeal ? 'meal' : 'break'];
            case 'descanso_salida':return ['in', $looksMeal ? 'meal' : 'break'];
            default: return [null, null];
        }
    }

    private function fromExcelSerialToYmdHms($num, string $base = '1900'): string
    {
        $n = (float) $num;if ($n <= 0) {
            return '';
        }

        $epochStr = ($base === '1904') ? '1904-01-01 00:00:00' : '1899-12-30 00:00:00';
        $dt       = \DateTime::createFromFormat('Y-m-d H:i:s', $epochStr, new \DateTimeZone('UTC'));
        $seconds  = (int) floor($n * 86400);
        $dt->modify('+' . $seconds . ' seconds');
        return $dt->format('Y-m-d H:i:s');
    }

    private function cleanHeaders(array $headers): array
    {
        return array_map(function ($h) {
            $h = (string) $h;
            $h = preg_replace('/^\xEF\xBB\xBF/', '', $h); // BOM
            return trim($h);
        }, $headers);
    }
    // === Añade esto dentro de ChecadorController ===

    /** Valida una muestra antes de importar.
     * Acepta que falte employee_key si viene nombre; exige fecha/hora parseada. */
    private function validatePreview(array $sample, array $cfg): array
    {
        if (! $sample) {
            return [false, 'Archivo vacío'];
        }

        $ok    = 0;
        $total = 0;
        $fails = [];
        foreach ($sample as $row) {
            $n = $this->normalizeRow($row, $cfg);
            $total++;

            $hasEmpKey = ! empty($n['employee_key']);
            $nameCol   = $cfg['employee_name']['col'] ?? '';
            $hasName   = $nameCol !== '' && ! empty($row[$nameCol]);
            $hasDT     = ! empty($n['datetime']);

            if (($hasEmpKey || $hasName) && $hasDT) {
                $ok++;
            } elseif (count($fails) < 10) {
                $fails[] = [
                    'emp_key'  => $hasEmpKey ? $n['employee_key'] : null,
                    'name'     => $hasName ? (string) $row[$nameCol] : null,
                    'fechaRaw' => $this->whyRawDatetime($row, $cfg),
                ];
            }
        }

        $rate = $ok / max(1, $total);
        if ($rate < 0.5) {
            // Mensaje compacto para ver rápido por qué falla
            return [false, 'Formato de columnas/fechas no reconocido. OK: ' . $ok . '/' . $total . '. Ejemplos: ' . json_encode($fails)];
        }
        return [true, null];
    }

    /** Devuelve el valor “crudo” de fecha/hora según el modo declarado, para diagnóstico. */
    private function whyRawDatetime(array $row, array $cfg)
    {
        $mode = $cfg['datetime']['mode'] ?? 'single';
        if ($mode === 'single') {
            $c = $cfg['datetime']['col'] ?? '';
            return $c !== '' ? ($row[$c] ?? null) : null;
        }
        if ($mode === 'excel_serial') {
            $c = $cfg['datetime']['serialCol'] ?? '';
            return $c !== '' ? ($row[$c] ?? null) : null;
        }
        // split
        $dc = $cfg['datetime']['dateCol'] ?? '';
        $tc = $cfg['datetime']['timeCol'] ?? '';
        return trim(($dc !== '' ? ($row[$dc] ?? '') : '') . ' ' . ($tc !== '' ? ($row[$tc] ?? '') : ''));
    }

}
