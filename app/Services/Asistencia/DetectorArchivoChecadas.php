<?php

namespace App\Services\Asistencia;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/** Solo lectura. Nunca ejecuta fórmulas ni inventa checadas. */
final class DetectorArchivoChecadas
{
    private const MAX_ROWS = 50000;
    private const MAX_COLS = 128;
    private const MAX_CELLS = 100000;
    private const MAX_MOVS = 100000;
    private const MAX_AVISOS = 1000; // Detalle acotado; avisos_total conserva el total exacto.
    private const ALIASES = [
        'numero' => ['trabajador','numero','numero de empleado','no empleado','no de empleado','employee id','employee number','id empleado','id de empleado','numero empleado'],
        'nombre' => ['nombre','name','employee name','nombre del empleado','nombre completo','colaborador'],
        'fecha' => ['fecha','date','dia'],
        'hora' => ['hora','checada','time'],
        'datetime' => ['tiempo','datetime','timestamp','fecha y hora','fecha hora','date time'],
        'tipo' => ['tiporegistro','tipo registro','tipo de registro','estado','status','movimiento'],
        'motivo' => ['motivo','reason'],
        'concepto' => ['concepto'],
        'dispositivo' => ['terminal','dispositivo','dispositivos','device'],
    ];

    public static function texto(mixed $v): string
    {
        if (!is_scalar($v)) return '';
        return trim((string)$v);
    }

    public static function normalizar(string $s): string
    {
        // No eliminar la ñ: no equivale a n. No usar coincidencias parciales.
        $s = strtr($s, ['Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','Ü'=>'u','Ñ'=>'ñ',
            'á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u', 'n' . "\u{0303}"=>'ñ','N' . "\u{0303}"=>'ñ']);
        $s = preg_replace('/[\x{0301}\x{0308}]/u','',$s) ?? $s;
        $s = function_exists('mb_strtolower') ? mb_strtolower($s,'UTF-8') : strtolower($s);
        return trim(preg_replace('/\s+/u',' ',$s) ?? $s);
    }

    /** Lectura de archivo original. Límites conservadores para evitar agotar memoria. */
    public function leer(string $path, string $ext): array
    {
        $ext = strtolower($ext);
        if (!is_file($path) || filesize($path) > 10 * 1024 * 1024) throw new DomainException('Archivo superior a 10 MB o no disponible.');
        if (!in_array($ext,['xls','xlsx','csv','txt'],true)) throw new DomainException('Formato de archivo no admitido.');
        if (in_array($ext,['csv','txt'],true)) return $this->detectar($this->leerTexto($path));
        if ($ext === 'xlsx') {
            $zip = new \ZipArchive();
            if ($zip->open($path) !== true) throw new DomainException('El archivo XLSX no es válido.');
            try {
                $total = 0;
                if ($zip->numFiles > 2000) throw new DomainException('Archivo XLSX demasiado complejo.');
                for ($i=0; $i<$zip->numFiles; $i++) {
                    $total += (int)($zip->statIndex($i)['size'] ?? 0);
                    if ($total > 20*1024*1024) throw new DomainException('Archivo XLSX descomprimido demasiado grande.');
                }
            } finally { $zip->close(); }
        }
        $reader = IOFactory::createReader($ext === 'xls' ? 'Xls' : 'Xlsx');
        if (!$reader->canRead($path)) throw new DomainException('El contenido no corresponde a la extensión del archivo.');
        $info = $reader->listWorksheetInfo($path);
        // No ignorar silenciosamente hojas de asistencia adicionales.
        $hojas = array_values(array_filter($info, fn($s)=>($s['totalRows'] ?? 0)>0 && ($s['totalColumns'] ?? 0)>0));
        if (count($hojas)!==1) throw new DomainException('Se requiere un archivo con una sola hoja de datos.');
        $h=$hojas[0];
        if ($h['totalRows']>self::MAX_ROWS || $h['totalColumns']>self::MAX_COLS || $h['totalRows']*$h['totalColumns']>self::MAX_CELLS) throw new DomainException('El reporte excede el tamaño permitido; divídalo por periodos.');
        $reader->setLoadSheetsOnly([$h['worksheetName']]);
        $reader->setReadDataOnly(false); // conservar formato de números de empleado (0001).
        $prevCalendar=Date::getExcelCalendar();
        Date::setExcelCalendar(Date::CALENDAR_WINDOWS_1900);
        $book=null;
        try {
            $book=$reader->load($path);
            $calendar=method_exists($book,'getExcelCalendar') ? $book->getExcelCalendar() : Date::getExcelCalendar();
            $ws=$book->getSheet(0); $rows=[];
            $rows=array_fill(1,$h['totalRows'],[]);
            // Coordenadas reales: también funciona con filas totalmente vacías.
            $coordinates=$ws->getCellCollection()->getCoordinates();
            if (count($coordinates)>self::MAX_CELLS) throw new DomainException('Demasiadas celdas en el archivo.');
            foreach ($coordinates as $coordinate) {
                $cell=$ws->getCell($coordinate); $rowIndex=$cell->getRow();
                if ($rowIndex>$h['totalRows'] || $cell->getColumn()==='') throw new DomainException('Dimensiones de la hoja inconsistentes.');
                if (in_array($cell->getDataType(),[DataType::TYPE_FORMULA,DataType::TYPE_ERROR],true)) {
                    $rows[$rowIndex][$cell->getColumn()] = "\0FORMULA"; continue;
                }
                $v=$cell->getValue();
                if (is_object($v) && method_exists($v,'getPlainText')) $v=$v->getPlainText();
                if (is_numeric($v) && !is_string($v) && $v>=0 && $v<1e15 && floor($v)==$v) {
                    $fmt=$cell->getStyle()->getNumberFormat()->getFormatCode();
                    if (preg_match('/^0{2,20}$/D',$fmt)) $v=str_pad(sprintf('%.0f',$v),strlen($fmt),'0',STR_PAD_LEFT);
                }
                if ($v!==null && $v!=='') $rows[$rowIndex][$cell->getColumn()]=$v;
            }
            return $this->detectar($rows,(int)$calendar);
        } finally {
            if ($book) $book->disconnectWorksheets();
            Date::setExcelCalendar($prevCalendar);
        }
    }

    private function leerTexto(string $path): array
    {
        $f=fopen($path,'rb'); if (!$f) throw new DomainException('No se pudo leer el archivo.');
        try {
            $sample=fgets($f); if ($sample===false) throw new DomainException('Archivo vacío.');
            $sample=preg_replace('/^\xEF\xBB\xBF/','',$sample);
            $counts=[]; foreach ([',',';',"\t"] as $sep) $counts[$sep]=count(str_getcsv($sample,$sep,'"',''));
            $max=max($counts); $seps=array_keys($counts,$max,true);
            if ($max<2 || count($seps)!==1) throw new DomainException('No se pudo determinar el separador del archivo de texto.');
            rewind($f); $rows=[]; $i=0; $nc=0;
            while (($r=fgetcsv($f,0,$seps[0],'"',''))!==false) {
                if (++$i>self::MAX_ROWS || count($r)>self::MAX_COLS || ($nc+=count($r))>self::MAX_CELLS) throw new DomainException('Archivo de texto demasiado grande.');
                if ($i===1) $r[0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$r[0]);
                foreach ($r as $v) if (!preg_match('//u',(string)$v)) throw new DomainException('Guarde el archivo de texto con codificación UTF-8.');
                $rows[$i]=$r;
            }
            return $rows;
        } finally { fclose($f); }
    }

    /** Entrada: filas numeradas, celdas por clave de columna; sin acceso a BD. */
    public function detectar(array $rows, int $calendar=1900): array
    {
        $candidates=[];
        foreach (array_slice($rows,0,30,true) as $rowNum=>$row) {
            $map=[]; $dates=[]; $ambiguous=false;
            foreach ($row as $col=>$value) {
                $s=self::normalizar(self::texto($value));
                $s=trim(str_replace(['.','_','#'],' ',$s)); $s=preg_replace('/\s+/',' ',$s);
                foreach (self::ALIASES as $key=>$aliases) if (in_array($s,$aliases,true)) {
                    if (array_key_exists($key,$map)) $ambiguous=true;
                    $map[$key]=$col;
                }
                // Matriz: exigir fechas completas, no interpretar números de encabezado como seriales.
                if (is_string($value) && preg_match('/^\d{4}[-\/]\d{1,2}[-\/]\d{1,2}$|^\d{1,2}\/\d{1,2}\/\d{4}$/D',trim($value))) {
                    $date=$this->fecha($value,$calendar); if ($date) $dates[$col]=$date;
                }
            }
            if (!isset($map['numero'],$map['nombre']) || $ambiguous) continue;
            $vertical=isset($map['tipo']) && (isset($map['datetime']) xor (isset($map['fecha'],$map['hora'])));
            if ($vertical && !$dates) $candidates[]=['fila'=>$rowNum,'formato'=>isset($map['datetime'])?'vertical_datetime':'vertical_fecha_hora','map'=>$map,'fechas'=>[]];
            elseif (count($dates)>=1 && !isset($map['tipo']) && !isset($map['datetime'])) {
                // Posición SW/EW solo cuando la convención está declarada por el reporte.
                $prev=[]; foreach ($rows as $n=>$rr) if ($n<$rowNum && $n>=($rowNum-3)) $prev=array_merge($prev,array_values($rr));
                $legend=self::normalizar(implode(' ',array_map([self::class,'texto'],$prev)));
                $sub=$rows[$rowNum+1]??[]; $valid=count(array_unique($dates))===count($dates);
                foreach ($dates as $col=>$d) if (!preg_match('/^sw\s*-\s*ew$/i',self::texto($sub[$col]??''))) $valid=false;
                if ($valid && preg_match('/sw\s*:\s*start-work\s*\|\s*ew\s*:\s*end-work/i',$legend)) $candidates[]=['fila'=>$rowNum,'formato'=>'matriz_sw_ew','map'=>$map,'fechas'=>$dates];
            }
        }
        if (count($candidates)!==1) throw new DomainException('No se pudo identificar un formato único de asistencia. Verifique encabezados, número, nombre, fechas y tipo de movimiento.');
        $det=$candidates[0]; $map=$det['map']; $matrix=$det['formato']==='matriz_sw_ew';
        $movs=[]; $personas=[]; $avisos=[]; $fechasReporte=[]; $filasRevision=[]; $stats=['filas_vacias'=>0,'faltas_declaradas'=>0,'celdas_sin_movimientos'=>0,'pares_incompletos'=>0,'movimientos_detectados'=>0,'movimientos_pendientes'=>0,'fechas_diferentes'=>0,'filas_revision'=>0,'avisos_total'=>0];
        $num=''; $nom='';
        $aviso=function(string $motivo,int $fila,array $extra=[])use(&$avisos,&$stats,&$filasRevision,&$num,&$nom){
            $filasRevision[$fila]=true; $stats['avisos_total']++;
            if(count($avisos)<self::MAX_AVISOS) $avisos[]=['motivo'=>$motivo,'fila'=>$fila,
                'numero'=>$num==="\0FORMULA"?'':$num,'nombre'=>$nom==="\0FORMULA"?'':$nom]+$extra;
        };
        $add=function(array $p,int $fila,string $dt,string $tipo,string $clase,?string $device,array $extra=[])use(&$movs,&$stats){
            if(count($movs)>=self::MAX_MOVS) throw new DomainException('Demasiados movimientos; divida el archivo.');
            $movs[]=$p+['fila'=>$fila,'datetime'=>$dt,'tipo'=>$tipo,'clase'=>$clase,'dispositivo'=>$device]+$extra; $stats['movimientos_detectados']++;
        };
        foreach ($rows as $n=>$r) {
            if ($n <= $det['fila']+($matrix?1:0)) continue;
            $get=fn($key)=>isset($map[$key])?($r[$map[$key]]??null):null;
            $num=self::texto($get('numero')); $nom=self::texto($get('nombre'));
            // No aceptar fórmulas en columnas semánticas ni fechas de la matriz.
            $used=array_merge(array_values($map),array_keys($det['fechas']));
            if (array_filter($used,fn($col)=>($r[$col]??null)==="\0FORMULA")) { $aviso('formula_en_columna_requerida',$n); continue; }
            if ((is_float($get('numero')) || is_int($get('numero'))) && (abs($get('numero'))>=1e15 || floor($get('numero'))!=$get('numero'))) { $aviso('numero_empleado_no_preciso',$n); continue; }
            if (!array_filter($r,fn($v)=>self::texto($v)!=='')) { $stats['filas_vacias']++; continue; }
            if ($num==='' && $nom==='') { $aviso('fila_sin_identificacion',$n); continue; }
            $p=['numero'=>$num,'nombre'=>$nom];
            $personas[json_encode([$num,self::normalizar($nom)],JSON_THROW_ON_ERROR)]=$p;
            if ($matrix) {
                foreach ($det['fechas'] as $col=>$date) {
                    $raw=self::texto($r[$col]??'');
                    if ($raw==='') { $stats['celdas_sin_movimientos']++; continue; }
                    $lines=preg_split('/\R/u',$raw); $pairs=[]; $bad=false;
                    foreach ($lines as $line) {
                        if (trim($line)==='') continue;
                        if (!preg_match('/^\s*((?:[01]\d|2[0-3]):[0-5]\d|--:--)\s+((?:[01]\d|2[0-3]):[0-5]\d|--:--)\s*$/D',$line,$m)) { $bad=true; break; }
                        $pairs[]=[$m[1],$m[2]];
                    }
                    if ($bad || !$pairs) { $aviso('celda_sw_ew_no_reconocida',$n,['columna'=>$col,'fecha'=>$date]); continue; }
                    $has=false; $previous=null;
                    // No adivinar la fecha de una salida nocturna ni de pares posteriores a medianoche.
                    foreach ($pairs as [$in,$out]) {
                        if ($in==='--:--' && $out==='--:--') continue;
                        $has=true;
                        if (($in!=='--:--' && $out!=='--:--' && $out<=$in) || ($previous!==null && (($in!=='--:--' && $in<$previous)||($out!=='--:--' && $out<$previous)))) {
                            $bad=true; break;
                        }
                        $previous=$out!=='--:--'?$out:$in;
                    }
                    if ($bad) { $stats['movimientos_pendientes']+=array_sum(array_map(fn($p)=>count(array_filter($p,fn($t)=>$t!=='--:--')),$pairs)); $aviso('fecha_movimiento_nocturno_ambigua',$n,['columna'=>$col,'fecha'=>$date]); continue; }
                    foreach ($pairs as $i=>[$in,$out]) {
                        if ($in==='--:--' && $out==='--:--') continue;
                        if ($in==='--:--' || $out==='--:--') { $stats['pares_incompletos']++; $aviso('par_incompleto',$n,['columna'=>$col,'fecha'=>$date,'par'=>$i+1,'entrada'=>$in==='--:--'?null:$in,'salida'=>$out==='--:--'?null:$out,'tipo'=>$in==='--:--'?'out':'in','fecha_hora'=>$date.' '.($in==='--:--'?$out:$in).':00']); }
                        foreach ([['in',$in],['out',$out]] as [$tipo,$hora]) if ($hora!=='--:--') $add($p,$n,$date.' '.$hora.':00',$tipo,'work',null,['columna'=>$col,'par'=>$i+1]);
                    }
                    if (!$has) $stats['celdas_sin_movimientos']++;
                }
                continue;
            }
            $raw=$get('datetime')??$get('hora');
            $date=isset($map['fecha'])?$this->fecha($get('fecha'),$calendar):null;
            if ($date) $fechasReporte[$date]=true;
            if (self::texto($raw)==='') {
                if (self::normalizar(self::texto($get('concepto')))==='falta') $stats['faltas_declaradas']++;
                else $aviso('sin_fecha_hora',$n);
                continue;
            }
            $dt=$this->datetime($raw,$calendar);
            if (isset($map['fecha']) && !$date) { $aviso('fecha_jornada_no_reconocida',$n); continue; }
            if (!$dt && $date) { $time=$this->hora($raw); if ($time!==null) $dt=$date.' '.$time; }
            if (!$dt) { $aviso('fecha_hora_no_reconocida',$n); continue; }
            if ($date && substr($dt,0,10)!==$date) { $stats['fechas_diferentes']++; $aviso('fecha_jornada_distinta_de_checada',$n,['fecha_jornada'=>$date,'fecha_checada'=>substr($dt,0,10),'fecha_hora'=>$dt]); }
            $movement=$this->movimiento(self::texto($get('tipo')),self::texto($get('motivo')));
            if (!$movement) { $aviso('tipo_movimiento_no_reconocido',$n,['fecha_hora'=>$dt]); continue; }
            $fechasReporte[substr($dt,0,10)]=true;
            $device=self::texto($get('dispositivo'));
            $add($p,$n,$dt,$movement[0],$movement[1],$device!==''?$device:null,['fecha_jornada'=>$date]);
        }
        $stats['filas_revision']=count($filasRevision);
        $ds=array_column($movs,'datetime'); $periodoMov=$ds?['desde'=>substr(min($ds),0,10),'hasta'=>substr(max($ds),0,10)]:null;
        $periodo=$fechasReporte?['desde'=>min(array_keys($fechasReporte)),'hasta'=>max(array_keys($fechasReporte))]:$periodoMov;
        if ($matrix) $periodo=['desde'=>min($det['fechas']),'hasta'=>max($det['fechas'])];
        return ['formato'=>$det['formato'],'fila_encabezados'=>$det['fila'],'columnas'=>$map,'periodo'=>$periodo,'periodo_movimientos'=>$periodoMov,'personas'=>array_values($personas),'movimientos'=>$movs,'resumen'=>$stats,'avisos'=>$avisos];
    }

    private function movimiento(string $tipo,string $motivo): ?array
    {
        $t=self::normalizar($tipo); $m=self::normalizar($motivo);
        $map=['entrada'=>['in','work'],'salida'=>['out','work'],'entrada de turno'=>['in','work'],'salida de turno'=>['out','work'],'entrada imprevista'=>['in','work'],'salida imprevista'=>['out','work'],'salida a comer'=>['out','meal'],'entrada de comer'=>['in','meal'],'in'=>['in','work'],'out'=>['out','work']];
        if (!isset($map[$t])) return null;
        [$direction,$class]=$map[$t];
        if ($m!=='') {
            $classes=['jornada'=>'work','work'=>'work','break'=>'break','descanso'=>'break','comida'=>'meal','meal'=>'meal','lunch'=>'meal'];
            if (!isset($classes[$m]) || ($class!=='work' && $classes[$m]!==$class)) return null;
            $class=$classes[$m];
        }
        return [$direction,$class];
    }

    private function serial(float $n,int $calendar): ?string
    {
        if (!is_finite($n) || $n<1 || $n>100000 || ($calendar===1900 && (int)$n===60)) return null;
        $base=$calendar===1904?'1904-01-01':($n<60?'1899-12-31':'1899-12-30');
        return (new DateTimeImmutable($base,new DateTimeZone('UTC')))->modify('+'.(int)round($n*86400).' seconds')->format('Y-m-d H:i:s');
    }

    private function fecha(mixed $v,int $calendar): ?string
    {
        $s=self::texto($v);
        if (is_numeric($s)) { $dt=$this->serial((float)$s,$calendar); return $dt?substr($dt,0,10):null; }
        if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})$/D',$s,$m)) [$y,$mo,$d]=[(int)$m[1],(int)$m[2],(int)$m[3]];
        elseif (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/D',$s,$m)) {
            if ((int)$m[1]<=12 && (int)$m[2]<=12 && (int)$m[1]!== (int)$m[2]) return null;
            [$y,$mo,$d]=[(int)$m[3],(int)$m[2],(int)$m[1]];
        }
        else return null;
        return checkdate($mo,$d,$y)&&$y>=1900&&$y<=2199?sprintf('%04d-%02d-%02d',$y,$mo,$d):null;
    }

    private function hora(mixed $v): ?string
    {
        $s=self::texto($v);
        if (is_numeric($s) && (float)$s>=0 && (float)$s<1) { $seconds=(int)round((float)$s*86400); return $seconds<86400?gmdate('H:i:s',$seconds):null; }
        if (!preg_match('/^(\d{1,2}):([0-5]\d)(?::([0-5]\d))?$/D',$s,$m) || (int)$m[1]>23) return null;
        return sprintf('%02d:%02d:%02d',(int)$m[1],(int)$m[2],(int)($m[3]??0));
    }

    private function datetime(mixed $v,int $calendar): ?string
    {
        $s=self::texto($v);
        if (is_numeric($s)) return $this->serial((float)$s,$calendar);
        if (!preg_match('/^(\S+)[ T](\S+)$/D',$s,$m)) return null;
        $d=$this->fecha($m[1],$calendar); $h=$this->hora($m[2]);
        return $d && $h!==null?$d.' '.$h:null;
    }
}
