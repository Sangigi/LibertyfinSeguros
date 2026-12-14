<?php
declare(strict_types=1);

namespace App\Models;

use App\Security\Tenant;
use App\Services\QueryCache;
class CotizacionModel extends BaseModel
{
    protected string $table = 'cotizaciones';
    protected int $cacheTtl = 90;
    protected array $defaultColumns = [
        'id', 'cliente_id', 'agente_id', 'compania', 'tipo_cobertura',
        'precio', 'deducible', 'vigencia', 'estado', 'fecha', 'folio', 'ramo',
    ];

    protected array $fillable = [
        'cliente_id'          => 'int',
        'agente_id'           => 'int',
        'compania'            => 'string',
        'tipo_cobertura'      => 'string',
        'precio'              => 'float',
        'deducible'           => 'float',
        'vigencia'            => 'string',
        'estado'              => 'string',
        'comentarios'         => 'string',
        'fecha'               => 'string',
        'folio'               => 'string',
        'ramo'                => 'string',
        'metodo_pago'         => 'string',
        'fecha_fin_vigencia'  => 'string',
    ];

    /**
     * Definición de "venta concretada" para operación/reportes:
     * - Estado explícito en "pagado", O
     * - Comprobante de pago subido (ya sea como documento en cotizacion_archivos
     *   con tipo_documento='comprobante_pago', o como registro en cotizacion_pagos con ruta).
     *
     * Esto permite que un coordinador vea la cotización aunque el asesor
     * aún no haya cambiado manualmente el estado, siempre que exista evidencia
     * de pago subida.
     */
    public static function ventaConcretadaSql(string $alias = 'co'): string
    {
        $a = $alias;
        // tenant-ok: fragmento correlacionado con la cotización {$a}, que ya
        // filtra por empresa la consulta que lo incluye
        return "("
            . "{$a}.estado = 'pagado'"
            . " OR EXISTS ("
            . "   SELECT 1 FROM cotizacion_archivos ca"
            . "   WHERE ca.cotizacion_id = {$a}.id"
            . "     AND ca.tipo_documento = 'comprobante_pago'"
            . "     AND ca.eliminado_en IS NULL"
            . " )"
            . " OR EXISTS ("
            . "   SELECT 1 FROM cotizacion_pagos cp"
            . "   WHERE cp.cotizacion_id = {$a}.id"
            . "     AND COALESCE(NULLIF(cp.ruta,''), NULLIF(cp.nombre_archivo,'')) IS NOT NULL"
            . " )"
            . ")";
    }

    /**
     * Si no hay PDF/imagen como archivo de cotización, devuelve metadatos alineados
     * con cotizacion_archivos usando el último registro en cotizacion_pagos con archivo.
     */
    public static function syntheticComprobantePagoDesdeTablaPagos(\PDO $db, int $cotizacionId): ?array
    {
        // Método estático: no hay $this para usar sqlEmpresa(), así que el
        // filtro se arma a mano con el mismo criterio que BaseModel.
        $filtraEmpresa = !Tenant::esGlobal();
        $params        = ['cotizacion_id' => $cotizacionId];
        if ($filtraEmpresa) {
            $params['__empresa'] = Tenant::requireId();
        }

        $st = $db->prepare(
            "SELECT nombre_original, nombre_archivo, ruta, creado_en
             FROM cotizacion_pagos
             WHERE cotizacion_id = :cotizacion_id
               AND COALESCE(NULLIF(ruta,''), NULLIF(nombre_archivo,'')) IS NOT NULL"
            . ($filtraEmpresa ? ' AND empresa_id = :__empresa' : '') . "
             ORDER BY COALESCE(creado_en, id) DESC
             LIMIT 1"
        );
        $st->execute($params);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $orig = trim((string) ($row['nombre_original'] ?: ''))
            ?: (string) ($row['nombre_archivo'] ?: 'Comprobante de pago');

        $rutaRaw = trim(str_replace('\\', '/', (string) ($row['ruta'] ?? '')));
        $archivoRelative = '';
        if ($rutaRaw !== '') {
            $archivoRelative = (string) preg_replace('#^\/?uploads\/?#i', '', $rutaRaw);
        }
        $nomArc = trim((string) ($row['nombre_archivo'] ?? ''));
        if ($archivoRelative === '' && $nomArc !== '') {
            // Compatibilidad: archivos nuevos guardan como cotizaciones/{id}/{archivo}
            $archivoRelative = 'cotizaciones/' . $cotizacionId . '/' . $nomArc;
        }

        return [
            'id'                => 0,
            'cotizacion_id'     => $cotizacionId,
            'tipo_documento'    => 'comprobante_pago',
            'nombre_original'   => $orig,
            'nombre_archivo'    => $nomArc,
            'subido_en'         => $row['creado_en'] ?? null,
            'idrive_subido'     => null,
            'idrive_borrado'    => null,
            'archivo_relative'  => $archivoRelative,
        ];
    }

    public static function docsListaTieneComprobantePago(array $docs): bool
    {
        foreach ($docs as $d) {
            if (($d['tipo_documento'] ?? '') === 'comprobante_pago') {
                return true;
            }
        }
        return false;
    }

    // ── Definición de campos extra por ramo ───────────────────────────────────
    // Devuelve la configuración que el frontend necesita para renderizar
    // el formulario de cotización con campos dinámicos según el ramo activo.

    public static function camposPorRamo(): array
    {
        return [
            'autos' => [
                ['key' => 'tipo_vehiculo', 'label' => 'Tipo de vehículo', 'type' => 'select',
                 'options' => ['auto'=>'Auto','suv_camioneta'=>'SUV / Camioneta',
                               'pickup'=>'Pickup','moto'=>'Moto',
                               'deportivo'=>'Deportivo','electrico'=>'Eléctrico','van'=>'Van']],
                ['key' => 'marca',   'label' => 'Marca',   'type' => 'text'],
                ['key' => 'modelo',  'label' => 'Modelo',  'type' => 'text'],
                ['key' => 'anio',    'label' => 'Año',     'type' => 'number'],
                ['key' => 'uso',     'label' => 'Uso',     'type' => 'select',
                 'options' => ['particular'=>'Particular','comercial'=>'Comercial','uber_didi'=>'Uber / DiDi']],
                ['key' => 'quemacocos', 'label' => 'Quemacocos', 'type' => 'select',
                 'options' => ['si'=>'Sí','no'=>'No']],
                ['key' => 'rines_lujo', 'label' => 'Rines de lujo', 'type' => 'select',
                 'options' => ['si'=>'Sí','no'=>'No']],
                ['key' => 'gps',     'label' => 'GPS instalado', 'type' => 'select',
                 'options' => ['si'=>'Sí','no'=>'No','no_se'=>'No sé']],
            ],
            'vida' => [
                ['key' => 'edad_asegurado',  'label' => 'Edad del asegurado',  'type' => 'number'],
                ['key' => 'sexo',            'label' => 'Sexo',                'type' => 'select',
                 'options' => ['masculino'=>'Masculino','femenino'=>'Femenino']],
                ['key' => 'suma_asegurada',  'label' => 'Suma asegurada (MXN)','type' => 'number'],
                ['key' => 'plazo_anos',      'label' => 'Plazo (años)',         'type' => 'number'],
                ['key' => 'beneficiarios',   'label' => 'Beneficiarios',        'type' => 'text',
                 'placeholder' => 'Ej: Cónyuge 50%, Hijo 50%'],
            ],
            'gastos_medicos' => [
                ['key' => 'edad_titular',      'label' => 'Edad del titular',    'type' => 'number'],
                ['key' => 'cobertura_maternidad','label' => 'Cubre maternidad', 'type' => 'select',
                 'options' => ['si'=>'Sí','no'=>'No']],
                ['key' => 'nivel_hospitalario', 'label' => 'Nivel hospitalario', 'type' => 'select',
                 'options' => ['basico'=>'Básico','intermedio'=>'Intermedio','premium'=>'Premium']],
                ['key' => 'suma_asegurada',    'label' => 'Suma asegurada (MXN)', 'type' => 'number'],
                ['key' => 'deducible_tipo',    'label' => 'Tipo de deducible',   'type' => 'select',
                 'options' => ['fijo'=>'Fijo','porcentaje'=>'Porcentaje']],
                ['key' => 'coaseguro_pct',     'label' => 'Coaseguro (%)',        'type' => 'number'],
            ],
            'empresas' => [
                ['key' => 'giro',                'label' => 'Giro / Industria',       'type' => 'text'],
                ['key' => 'num_empleados',       'label' => 'Número de empleados',    'type' => 'number'],
                ['key' => 'facturacion_anual',   'label' => 'Facturación anual (MXN)','type' => 'number'],
                ['key' => 'tipo_cobertura_emp',  'label' => 'Tipo de cobertura',      'type' => 'select',
                 'options' => ['responsabilidad_civil'=>'Responsabilidad Civil',
                               'daños'=>'Daños a inmueble',
                               'vida_grupo'=>'Vida en grupo',
                               'gmm_colectivo'=>'GMM Colectivo']],
                ['key' => 'num_asegurados',      'label' => 'Personas a asegurar',    'type' => 'number'],
                ['key' => 'incluye_dependientes','label' => 'Incluye dependientes',   'type' => 'select',
                 'options' => ['si'=>'Sí','no'=>'No']],
            ],
        ];
    }

    // ── Catálogos de la empresa ───────────────────────────────────────────────
    // Las listas de ramos, aseguradoras, coberturas y documentos ya no viven
    // aquí: son de cada empresa (CatalogoModel). Estos atajos las dan con la
    // forma que esperan las pantallas de cotización y emisión. Todos leen el
    // catálogo de la empresa activa, así que necesitan empresa en contexto.

    /**
     * Coberturas que se ofrecen en cada ramo, para el selector en formularios.
     * Incluye los ramos apagados: un registro viejo de ese ramo sigue
     * necesitando su lista al editarse.
     *
     * @return array<string,list<string>> ramo => etiquetas activas, en orden
     */
    public static function coberturasPorRamo(): array
    {
        return self::etiquetasPorRamo(CatalogoModel::COBERTURA);
    }

    /**
     * Compañías que se ofrecen en cada ramo (misma forma que coberturasPorRamo()).
     *
     * @return array<string,list<string>> ramo => etiquetas activas, en orden
     */
    public static function companiasPorRamo(): array
    {
        return self::etiquetasPorRamo(CatalogoModel::ASEGURADORA);
    }

    /**
     * Nombre de cada ramo para mostrar registros, también de los ramos que la
     * empresa ya apagó. Si el catálogo no tuviera alguno, queda el nombre por
     * defecto.
     *
     * @return array<string,string> clave => etiqueta
     */
    public static function etiquetasRamo(): array
    {
        return (new CatalogoModel())->ramos(false) + CatalogoModel::RAMOS;
    }

    /**
     * Nombre e ícono de cada ramo, listos para pasarlos al JS de una pantalla.
     *
     * @return array<string,array{label:string,icono:string}>
     */
    public static function infoRamos(): array
    {
        $info = [];
        foreach (self::etiquetasRamo() as $clave => $etiqueta) {
            $info[$clave] = [
                'label' => $etiqueta,
                'icono' => CatalogoModel::ICONOS_RAMO[$clave] ?? 'clipboard',
            ];
        }

        return $info;
    }

    /**
     * Nombre de cada tipo de documento. Gana el nombre que el ramo le da;
     * después, el de cualquier otro ramo; por último, el nombre por defecto.
     *
     * @return array<string,string> tipo_documento => etiqueta
     */
    public static function etiquetasDocumento(string $ramo = ''): array
    {
        $catalogo = new CatalogoModel();
        $delRamo  = $ramo !== '' ? $catalogo->etiquetas(CatalogoModel::DOCUMENTO, $ramo, false) : [];

        return $delRamo
            + $catalogo->etiquetas(CatalogoModel::DOCUMENTO, '', false)
            + CatalogoModel::DOCUMENTOS;
    }

    /**
     * Documentos que el coordinador revisa para emitir una póliza NUEVA del
     * ramo: los que el catálogo marca como requeridos más el comprobante de
     * pago, que lo pide el propio flujo. Las renovaciones tienen su regla
     * aparte (solo el comprobante) y no pasan por aquí.
     *
     * @return list<string>
     */
    public static function documentosEmision(string $ramo): array
    {
        $docs   = (new CatalogoModel())->requeridos($ramo);
        $docs[] = 'comprobante_pago';

        return array_values(array_unique($docs));
    }

    /**
     * Valida un ramo que llega por la URL o por un formulario: devuelve la
     * clave si está entre $ramos (clave => etiqueta), o null si no.
     */
    public static function ramoDeParametro(mixed $valor, array $ramos): ?string
    {
        return is_string($valor) && $valor !== '' && array_key_exists($valor, $ramos) ? $valor : null;
    }

    /**
     * Opciones de un <select> o de un filtro de aseguradora o cobertura.
     *
     * Primero las del catálogo, en su orden; después, ordenados, los valores
     * ya guardados que no estén entre ellas. Las cotizaciones guardan el
     * texto, no una referencia al catálogo: si una aseguradora se renombró,
     * se apagó o se borró, el registro conserva el nombre de antes, y al
     * editarlo o al filtrar por él tiene que seguir apareciendo.
     *
     * @param  iterable<string>      $etiquetas Las del catálogo.
     * @param  iterable<string|null> $valores   Los guardados en los registros.
     * @return list<string>
     */
    public static function opcionesConValores(iterable $etiquetas, iterable $valores): array
    {
        $opciones = [];
        foreach ($etiquetas as $etiqueta) {
            $etiqueta = (string) $etiqueta;
            if ($etiqueta !== '' && !in_array($etiqueta, $opciones, true)) {
                $opciones[] = $etiqueta;
            }
        }

        $extra = [];
        foreach ($valores as $valor) {
            $valor = (string) $valor;
            if (trim($valor) !== '' && !in_array($valor, $opciones, true) && !in_array($valor, $extra, true)) {
                $extra[] = $valor;
            }
        }
        sort($extra, SORT_NATURAL | SORT_FLAG_CASE);

        return array_merge($opciones, $extra);
    }

    /** @return array<string,list<string>> */
    private static function etiquetasPorRamo(string $tipo): array
    {
        $catalogo = new CatalogoModel();
        $porRamo  = [];

        foreach (array_keys($catalogo->ramos(false)) as $ramo) {
            $porRamo[$ramo] = array_values($catalogo->etiquetas($tipo, $ramo));
        }

        return $porRamo;
    }

    // ── Lectura ───────────────────────────────────────────────────────────────

    public function getByAgenteId(int $agenteId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT * FROM cotizaciones WHERE agente_id = :agente_id' . $this->sqlEmpresa() . '
             ORDER BY fecha_creacion DESC'
        );
        $stmt->execute($this->bindEmpresa(['agente_id' => $agenteId]));
        return $stmt->fetchAll();
    }

    public function getByClienteId(int $clienteId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT * FROM cotizaciones WHERE cliente_id = :cliente_id' . $this->sqlEmpresa() . '
             ORDER BY fecha_creacion DESC'
        );
        $stmt->execute($this->bindEmpresa(['cliente_id' => $clienteId]));
        return $stmt->fetchAll();
    }

    public function getByIdYAgente(int $id, int $agenteId): ?array
    {
        $stmt = $this->db()->prepare(
            'SELECT * FROM cotizaciones WHERE id = :id AND agente_id = :agente_id'
            . $this->sqlEmpresa()
        );
        $stmt->execute($this->bindEmpresa(['id' => $id, 'agente_id' => $agenteId]));
        return $stmt->fetch() ?: null;
    }

    /**
     * Lista completa con JOIN a cliente.
     * Filtra por ramo si se proporciona — cuando $ramo es null muestra todas.
     * Incluye detalles extra de cotizacion_detalles si existen.
     */
    public function getAllConCliente(int $agenteId, ?string $ramo = null): array
    {
        $ramoFilter = $ramo ? 'AND co.ramo = :ramo' : '';
        $stmt = $this->db()->prepare(
            "SELECT co.id, co.cliente_id,
                    CONCAT(cl.nombre,' ',cl.apellido_paterno,' ',cl.apellido_materno) AS cliente_nombre,
                    cl.correo AS cliente_correo,
                    CASE co.ramo
                        WHEN 'autos' THEN CONCAT(
                            UPPER(SUBSTRING(COALESCE(cl.marca,''),1,1)),
                            LOWER(SUBSTRING(COALESCE(cl.marca,''),2)),
                            ' ', COALESCE(cl.modelo,''),
                            ' ', COALESCE(cl.anio_vehiculo,'')
                        )
                        WHEN 'empresas' THEN COALESCE(cl.giro_empresa,'Empresa')
                        ELSE ''
                    END AS vehiculo,
                    co.compania, co.tipo_cobertura, co.precio, co.deducible, co.vigencia,
                    co.estado, co.fecha, co.fecha_creacion,
                    COALESCE(co.comentarios,'')   AS comentarios,
                    COALESCE(co.folio,'')          AS folio,
                    COALESCE(co.ramo,'autos')      AS ramo,
                    COALESCE(co.emision_estado,'pendiente') AS emision_estado,
                    COALESCE(
                        co.fecha_fin_vigencia,
                        CASE co.vigencia
                            WHEN '1 año'      THEN DATE_ADD(co.fecha, INTERVAL 1 YEAR)
                            WHEN '2 años'     THEN DATE_ADD(co.fecha, INTERVAL 2 YEAR)
                            WHEN 'Anual'      THEN DATE_ADD(co.fecha, INTERVAL 1 YEAR)
                            WHEN '1 mes'      THEN DATE_ADD(co.fecha, INTERVAL 1 MONTH)
                            WHEN 'Mensual'    THEN DATE_ADD(co.fecha, INTERVAL 1 MONTH)
                            WHEN '6 meses'    THEN DATE_ADD(co.fecha, INTERVAL 6 MONTH)
                            WHEN 'Semestral'  THEN DATE_ADD(co.fecha, INTERVAL 6 MONTH)
                            WHEN '3 meses'    THEN DATE_ADD(co.fecha, INTERVAL 3 MONTH)
                            WHEN 'Trimestral' THEN DATE_ADD(co.fecha, INTERVAL 3 MONTH)
                            ELSE NULL
                        END
                    ) AS fecha_fin_vigencia,
                    cd.detalles AS detalles_ramo
             FROM cotizaciones co
             JOIN clientes cl ON cl.id = co.cliente_id
             LEFT JOIN cotizacion_detalles cd ON cd.cotizacion_id = co.id
             WHERE co.agente_id = :agente_id {$ramoFilter}" . $this->sqlEmpresa('co') . "
             ORDER BY co.fecha DESC, co.id DESC"
        );
        $params = ['agente_id' => $agenteId];
        if ($ramo) { $params['ramo'] = $ramo; }
        $stmt->execute($this->bindEmpresa($params));
        $rows = $stmt->fetchAll();

        // Decodificar JSON de detalles_ramo
        foreach ($rows as &$row) {
            $row['detalles_ramo'] = !empty($row['detalles_ramo'])
                ? json_decode($row['detalles_ramo'], true)
                : [];
        }
        unset($row);

        return $rows;
    }

    public function getByIdConCliente(int $id, int $agenteId): ?array
    {
        $stmt = $this->db()->prepare(
            "SELECT co.*,
                    CONCAT(cl.nombre,' ',cl.apellido_paterno,' ',cl.apellido_materno) AS cliente_nombre,
                    cl.correo AS cliente_correo, cl.marca, cl.modelo, cl.anio_vehiculo,
                    cl.giro_empresa, cl.num_empleados,
                    cd.detalles AS detalles_ramo
             FROM cotizaciones co
             JOIN clientes cl ON cl.id = co.cliente_id
             LEFT JOIN cotizacion_detalles cd ON cd.cotizacion_id = co.id
             WHERE co.id = :id AND co.agente_id = :agente_id" . $this->sqlEmpresa('co')
        );
        $stmt->execute($this->bindEmpresa(['id' => $id, 'agente_id' => $agenteId]));
        $row = $stmt->fetch();
        if (!$row) return null;
        $row['detalles_ramo'] = !empty($row['detalles_ramo'])
            ? json_decode($row['detalles_ramo'], true)
            : [];
        return $row;
    }

    // ── Detalles por ramo ─────────────────────────────────────────────────────

    /**
     * Guarda o actualiza los campos extra de una cotización por ramo.
     * $detalles es un array asociativo libre según el ramo.
     */
    public function guardarDetalles(int $cotizacionId, string $ramo, array $detalles): void
    {
        $json = json_encode($detalles, JSON_UNESCAPED_UNICODE);
        $this->db()->prepare(
            "INSERT INTO cotizacion_detalles (cotizacion_id, ramo, detalles, empresa_id)
             VALUES (:cotizacion_id, :ramo, :detalles, :empresa_id)
             ON DUPLICATE KEY UPDATE ramo = VALUES(ramo), detalles = VALUES(detalles)"
        )->execute([
            'cotizacion_id' => $cotizacionId,
            'ramo'          => $ramo,
            'detalles'      => $json,
            'empresa_id'    => Tenant::requireId(),
        ]);
    }

    /**
     * Obtiene los detalles extra de una cotización.
     */
    public function getDetalles(int $cotizacionId): array
    {
        $stmt = $this->db()->prepare(
            'SELECT ramo, detalles FROM cotizacion_detalles WHERE cotizacion_id = :cotizacion_id'
            . $this->sqlEmpresa()
        );
        $stmt->execute($this->bindEmpresa(['cotizacion_id' => $cotizacionId]));
        $row = $stmt->fetch();
        if (!$row) return [];
        return json_decode($row['detalles'], true) ?? [];
    }

    // ── Estadísticas ──────────────────────────────────────────────────────────

    public function getKpis(int $agenteId, ?string $ramo = null): array
    {
        $ramoFilter = $ramo ? 'AND ramo = :ramo' : '';
        $ventaSql   = self::ventaConcretadaSql('cotizaciones');
        $stmt = $this->db()->prepare(
            "SELECT COUNT(*) AS cotizaciones_total,
                    SUM(YEAR(fecha_creacion)=YEAR(NOW()) AND MONTH(fecha_creacion)=MONTH(NOW())) AS cotizaciones_mes,
                    SUM({$ventaSql}) AS ventas_total,
                    SUM({$ventaSql} AND YEAR(fecha_creacion)=YEAR(NOW()) AND MONTH(fecha_creacion)=MONTH(NOW())) AS ventas_mes,
                    SUM(CASE WHEN {$ventaSql} THEN precio ELSE 0 END) AS ingreso_total,
                    SUM(CASE WHEN {$ventaSql} AND YEAR(fecha_creacion)=YEAR(NOW()) AND MONTH(fecha_creacion)=MONTH(NOW()) THEN precio ELSE 0 END) AS ingreso_mes,
                    AVG(CASE WHEN {$ventaSql} THEN precio END) AS ticket_promedio
             FROM cotizaciones
             WHERE agente_id = :agente_id {$ramoFilter}" . $this->sqlEmpresa()
        );
        $params = ['agente_id' => $agenteId];
        if ($ramo) { $params['ramo'] = $ramo; }
        $stmt->execute($this->bindEmpresa($params));
        $d  = $stmt->fetch();
        $ct = (int)($d['cotizaciones_total'] ?? 0);
        $vt = (int)($d['ventas_total']       ?? 0);

        return [
            'cotizaciones_total' => $ct,
            'cotizaciones_mes'   => (int)($d['cotizaciones_mes']  ?? 0),
            'ventas_total'       => $vt,
            'ventas_mes'         => (int)($d['ventas_mes']        ?? 0),
            'ingreso_total'      => (float)($d['ingreso_total']   ?? 0),
            'ingreso_mes'        => (float)($d['ingreso_mes']     ?? 0),
            'ticket_promedio'    => (float)($d['ticket_promedio'] ?? 0),
            'tasa_conversion'    => $ct > 0 ? round($vt / $ct * 100, 1) : 0,
        ];
    }

    public function countEnviadas(int $agenteId, ?string $ramo = null): int
    {
        return (int) QueryCache::remember(
            table: 'cotizaciones',
            key:   "countEnviadas:{$agenteId}:{$ramo}",
            ttl:   90,
            fn:    function () use ($agenteId, $ramo): int {
                $ramoFilter = $ramo ? 'AND ramo = :ramo' : '';
                $stmt = $this->db()->prepare(
                    "SELECT COUNT(*) FROM cotizaciones
                     WHERE agente_id = :agente_id
                       AND estado = 'enviada' {$ramoFilter}" . $this->sqlEmpresa()
                );
                $params = ['agente_id' => $agenteId];
                if ($ramo) { $params['ramo'] = $ramo; }
                $stmt->execute($this->bindEmpresa($params));
                return (int) $stmt->fetchColumn();
            }
        );
    }

    public function contarPorRamo(int $agenteId): array
    {
        return QueryCache::remember(
            table: 'cotizaciones',
            key:   "contarPorRamo:{$agenteId}",
            ttl:   90,
            fn:    function () use ($agenteId): array {
                $stmt = $this->db()->prepare(
                    "SELECT ramo, COUNT(*) AS cotizaciones, SUM(" . self::ventaConcretadaSql('cotizaciones') . ") AS ventas
                     FROM cotizaciones WHERE agente_id = :agente_id" . $this->sqlEmpresa() . "
                     GROUP BY ramo"
                );
                $stmt->execute($this->bindEmpresa(['agente_id' => $agenteId]));
                // Todos los ramos que conoce el código, activos o no: los
                // registros de un ramo apagado se siguen contando.
                $ramos = array_fill_keys(
                    array_keys(CatalogoModel::RAMOS),
                    ['cotizaciones'=>0,'ventas'=>0]
                );
                foreach ($stmt->fetchAll() as $row) {
                    if (isset($ramos[$row['ramo']])) {
                        $ramos[$row['ramo']] = [
                            'cotizaciones' => (int)$row['cotizaciones'],
                            'ventas'       => (int)$row['ventas'],
                        ];
                    }
                }
                return $ramos;
            }
        );
    }

    public function getEvolucionMensual(int $agenteId, ?string $ramo = null): array
    {
        return QueryCache::remember(
            table: 'cotizaciones',
            key:   "evolucionMensual:{$agenteId}:{$ramo}",
            ttl:   120, // TTL un poco más alto ya que es un reporte histórico pesado
            fn:    function () use ($agenteId, $ramo): array {
                $ramoFiltroClientes = '';
                $ramoFiltroCot      = '';

                if ($ramo) {
                    // El ramo va como parámetro preparado, no interpolado en el SQL.
                    // Cada subconsulta necesita el suyo: PDO no admite repetir
                    // un placeholder con nombre dentro de la misma sentencia.
                    $ramoFiltroClientes = ' AND ramo = :ramo_cl';
                    $ramoFiltroCot      = ' AND ramo = :ramo_co';
                }

                // Por el mismo motivo, la segunda subconsulta lleva :__empresa2.
                $empresaCot = $this->filtraPorEmpresa() ? ' AND empresa_id = :__empresa2' : '';

                $stmt = $this->db()->prepare(
                    "SELECT DATE_FORMAT(meses.mes_inicio,'%b') AS mes,
                            COALESCE(cl.total,0)    AS clientes,
                            COALESCE(co.total,0)    AS cotizaciones,
                            COALESCE(co.ventas,0)   AS ventas,
                            COALESCE(co.ingresos,0) AS ingresos
                     FROM (
                         SELECT DATE_FORMAT(DATE_SUB(LAST_DAY(NOW()),INTERVAL n MONTH),'%Y-%m-01') AS mes_inicio
                         FROM (SELECT 0 n UNION SELECT 1 UNION SELECT 2
                               UNION SELECT 3 UNION SELECT 4 UNION SELECT 5) nums
                     ) meses
                     LEFT JOIN (
                         SELECT DATE_FORMAT(fecha_registro,'%Y-%m-01') AS m, COUNT(*) AS total
                         FROM clientes
                         WHERE agente_id = :agente_cl{$ramoFiltroClientes}" . $this->sqlEmpresa() . "
                         GROUP BY m
                     ) cl ON cl.m = meses.mes_inicio
                     LEFT JOIN (
                         SELECT DATE_FORMAT(fecha_creacion,'%Y-%m-01') AS m,
                                COUNT(*) AS total,
                                SUM(" . self::ventaConcretadaSql('cotizaciones') . ") AS ventas,
                                SUM(CASE WHEN " . self::ventaConcretadaSql('cotizaciones') . " THEN precio ELSE 0 END) AS ingresos
                         FROM cotizaciones
                         WHERE agente_id = :agente_co{$ramoFiltroCot}{$empresaCot}
                         GROUP BY m
                     ) co ON co.m = meses.mes_inicio
                     ORDER BY meses.mes_inicio ASC"
                );

                $params = $this->bindEmpresa(['agente_cl' => $agenteId, 'agente_co' => $agenteId]);
                if ($ramo) {
                    $params['ramo_cl'] = $ramo;
                    $params['ramo_co'] = $ramo;
                }
                if (isset($params['__empresa'])) {
                    $params['__empresa2'] = $params['__empresa'];
                }
                $stmt->execute($params);
                return array_map(fn($e) => [
                    'mes'          => $e['mes'],
                    'clientes'     => (int)   $e['clientes'],
                    'cotizaciones' => (int)   $e['cotizaciones'],
                    'ventas'       => (int)   $e['ventas'],
                    'ingresos'     => (float) $e['ingresos'],
                ], $stmt->fetchAll());
            }
        );
    }

    public function getRecientsGlobal(int $limit = 20): array
    {
        $stmt = $this->db()->prepare(
            "SELECT co.id, co.folio, co.ramo, co.compania, co.tipo_cobertura,
                    co.precio, co.estado, co.fecha, co.vigencia,
                    COALESCE(
                        co.fecha_fin_vigencia,
                        CASE co.vigencia
                            WHEN '1 año'      THEN DATE_ADD(co.fecha, INTERVAL 1 YEAR)
                            WHEN '2 años'     THEN DATE_ADD(co.fecha, INTERVAL 2 YEAR)
                            WHEN 'Anual'      THEN DATE_ADD(co.fecha, INTERVAL 1 YEAR)
                            WHEN '1 mes'      THEN DATE_ADD(co.fecha, INTERVAL 1 MONTH)
                            WHEN 'Mensual'    THEN DATE_ADD(co.fecha, INTERVAL 1 MONTH)
                            WHEN '6 meses'    THEN DATE_ADD(co.fecha, INTERVAL 6 MONTH)
                            WHEN 'Semestral'  THEN DATE_ADD(co.fecha, INTERVAL 6 MONTH)
                            WHEN '3 meses'    THEN DATE_ADD(co.fecha, INTERVAL 3 MONTH)
                            WHEN 'Trimestral' THEN DATE_ADD(co.fecha, INTERVAL 3 MONTH)
                            ELSE NULL
                        END
                    ) AS fecha_fin_vigencia,
                    CONCAT(cl.nombre,' ',cl.apellido_paterno) AS cliente_nombre,
                    CONCAT(a.nombre,' ',a.apellido)           AS agente_nombre
             FROM cotizaciones co
             JOIN clientes cl ON cl.id = co.cliente_id
             JOIN agentes  a  ON a.id  = co.agente_id
             WHERE 1=1" . $this->sqlEmpresa('co') . "
             ORDER BY co.fecha DESC, co.id DESC LIMIT :limit"
        );
        $stmt->execute($this->bindEmpresa(['limit' => $limit]));
        return $stmt->fetchAll();
    }

    // ── Escritura ─────────────────────────────────────────────────────────────

    /**
     * Crea una nueva cotización, genera su folio y opcionalmente guarda
     * los detalles por ramo en cotizacion_detalles.
     *
     * El campo `precio` es OPCIONAL: puede ser 0 o null cuando aún no se
     * tiene la prima definitiva — la BD admite NULL en esa columna.
     *
     * @param array $data         Campos principales de la cotización.
     * @param array $detallesRamo Campos extra del ramo (marca, modelo, edad…).
     * @return int ID de la cotización creada.
     */
    public function crear(array $data, array $detallesRamo = []): int
    {
        // Precio es opcional: normalizar null / '' / 0 → 0.0
        if (!isset($data['precio']) || $data['precio'] === '' || $data['precio'] === null) {
            $data['precio'] = 0.0;
        }
        $data['precio'] = (float) $data['precio'];

        // Deducible también opcional
        if (!isset($data['deducible']) || $data['deducible'] === '' || $data['deducible'] === null) {
            $data['deducible'] = 0.0;
        }
        $data['deducible'] = (float) $data['deducible'];

        // Valores por defecto
        $data['estado']  = $data['estado']  ?? 'pendiente';
        $data['fecha']   = $data['fecha']   ?? date('Y-m-d');
        $data['ramo']    = $data['ramo']    ?? 'autos';
        $data['vigencia'] = $data['vigencia'] ?? '';

        // Generar folio automáticamente
        $estadoF = $data['estado_folio'] ?? 'N';
        unset($data['estado_folio']); // no es columna de cotizaciones
        $data['folio'] = $this->generarFolio(
            (int)$data['agente_id'],
            (string)$data['ramo'],
            (string)$data['tipo_cobertura'],
            $estadoF
        );

        // Insertar usando el insert() heredado de BaseModel
        $cotizacionId = $this->insert($data);

        // Guardar detalles de ramo si se proporcionaron
        if (!empty($detallesRamo) && $cotizacionId) {
            $this->guardarDetalles($cotizacionId, (string)$data['ramo'], $detallesRamo);
        }

        return $cotizacionId;
    }

    /**
     * Actualiza estado de una cotización.
     */
    public function updateEstado(int $id, string $estado, string $comentarios = ''): bool
    {
        $stmt = $this->db()->prepare(
            "UPDATE cotizaciones
             SET estado = :estado, comentarios = COALESCE(NULLIF(:comentarios,''), comentarios)
             WHERE id = :id" . $this->sqlEmpresa()
        );
        return $stmt->execute($this->bindEmpresa([
            'estado' => $estado, 'comentarios' => $comentarios, 'id' => $id,
        ]));
    }

    public function updateMetodoPago(int $id, int $agenteId, string $metodo): bool
    {
        $stmt = $this->db()->prepare(
            'UPDATE cotizaciones SET metodo_pago = :metodo
             WHERE id = :id AND agente_id = :agente_id' . $this->sqlEmpresa()
        );
        return $stmt->execute($this->bindEmpresa([
            'metodo' => $metodo, 'id' => $id, 'agente_id' => $agenteId,
        ]));
    }

    // ── Archivos ──────────────────────────────────────────────────────────────

    public function adjuntarArchivo(int $cotizacionId, int $agenteId, string $tipoDocumento, string $nombreOriginal, string $nombreArchivo, string $ruta): int
    {
        $this->db()->prepare(
            'INSERT INTO cotizacion_archivos
             (cotizacion_id, agente_id, tipo_documento, nombre_original, nombre_archivo, ruta, empresa_id)
             VALUES (:cotizacion_id,:agente_id,:tipo_documento,:nombre_original,:nombre_archivo,:ruta,:empresa_id)'
        )->execute([
            'cotizacion_id'   => $cotizacionId,
            'agente_id'       => $agenteId,
            'tipo_documento'  => $tipoDocumento,
            'nombre_original' => $nombreOriginal,
            'nombre_archivo'  => $nombreArchivo,
            'ruta'            => $ruta,
            'empresa_id'      => Tenant::requireId(),
        ]);
        return (int) $this->db()->lastInsertId();
    }

    /**
     * Reemplaza el archivo existente de un tipo para una cotización:
     * - Soft-delete del registro anterior en BD.
     * - Inserta el nuevo registro.
     * - Devuelve la ruta física del archivo anterior (para borrarlo del disco).
     */
    public function reemplazarArchivo(int $cotizacionId, int $agenteId, string $tipoDocumento, string $nombreOriginal, string $nombreArchivo, string $ruta): array
    {
        $db = $this->db();

        // Obtener el archivo anterior activo del mismo tipo
        $stmt = $db->prepare(
            'SELECT id, ruta FROM cotizacion_archivos
             WHERE cotizacion_id = :cotizacion_id AND tipo_documento = :tipo_documento
               AND eliminado_en IS NULL' . $this->sqlEmpresa() . '
             ORDER BY subido_en DESC LIMIT 1'
        );
        $stmt->execute($this->bindEmpresa([
            'cotizacion_id' => $cotizacionId, 'tipo_documento' => $tipoDocumento,
        ]));
        $anterior = $stmt->fetch() ?: null;

        // Soft-delete del registro anterior
        if ($anterior) {
            $db->prepare(
                'UPDATE cotizacion_archivos SET eliminado_en = NOW() WHERE id = :id'
                . $this->sqlEmpresa()
            )->execute($this->bindEmpresa(['id' => $anterior['id']]));
        }

        // Insertar el nuevo
        $db->prepare(
            'INSERT INTO cotizacion_archivos
             (cotizacion_id, agente_id, tipo_documento, nombre_original, nombre_archivo, ruta, empresa_id)
             VALUES (:cotizacion_id,:agente_id,:tipo_documento,:nombre_original,:nombre_archivo,:ruta,:empresa_id)'
        )->execute([
            'cotizacion_id'   => $cotizacionId,
            'agente_id'       => $agenteId,
            'tipo_documento'  => $tipoDocumento,
            'nombre_original' => $nombreOriginal,
            'nombre_archivo'  => $nombreArchivo,
            'ruta'            => $ruta,
            'empresa_id'      => Tenant::requireId(),
        ]);

        return [
            'nuevo_id'    => (int) $db->lastInsertId(),
            'ruta_previa' => $anterior['ruta'] ?? null,
        ];
    }

    public function getArchivos(int $cotizacionId): array
    {
        $stmt = $this->db()->prepare(
            "SELECT ca.*, CONCAT(a.nombre,' ',a.apellido) AS agente_nombre
             FROM cotizacion_archivos ca JOIN agentes a ON a.id = ca.agente_id
             WHERE ca.cotizacion_id = :cotizacion_id AND ca.eliminado_en IS NULL"
            . $this->sqlEmpresa('ca') . "
             ORDER BY ca.subido_en DESC"
        );
        $stmt->execute($this->bindEmpresa(['cotizacion_id' => $cotizacionId]));
        return $stmt->fetchAll();
    }

    public function marcarIdriveSubido(int $archivoId): void
    {
        $this->db()->prepare(
            'UPDATE cotizacion_archivos SET idrive_subido = NOW() WHERE id = :id'
            . $this->sqlEmpresa()
        )->execute($this->bindEmpresa(['id' => $archivoId]));
    }

    public function marcarBorradoLocal(int $archivoId): void
    {
        $this->db()->prepare(
            'UPDATE cotizacion_archivos SET idrive_borrado = NOW() WHERE id = :id'
            . $this->sqlEmpresa()
        )->execute($this->bindEmpresa(['id' => $archivoId]));
    }

    // ── Reportes ──────────────────────────────────────────────────────────────

    public function getReporteExportable(?int $agenteId = null, ?string $fechaDesde = null, ?string $fechaHasta = null, ?string $estado = null, ?string $ramo = null): array
    {
        $where  = ['1=1'];
        $params = [];

        if ($agenteId)   { $where[] = 'co.agente_id = :agente_id';   $params['agente_id']   = $agenteId; }
        if ($fechaDesde) { $where[] = 'co.fecha >= :fecha_desde';    $params['fecha_desde'] = $fechaDesde; }
        if ($fechaHasta) { $where[] = 'co.fecha <= :fecha_hasta';    $params['fecha_hasta'] = $fechaHasta; }
        if ($estado)     { $where[] = 'co.estado = :estado';         $params['estado']      = $estado; }
        if ($ramo)       { $where[] = 'co.ramo = :ramo';             $params['ramo']        = $ramo; }

        $sql = "SELECT co.folio, co.fecha, co.estado, co.precio, co.tipo_cobertura,
                       co.compania, co.vigencia, co.deducible, co.fecha_fin_vigencia,
                       COALESCE(co.metodo_pago,'') AS metodo_pago,
                       CONCAT(cl.nombre,' ',cl.apellido_paterno,' ',COALESCE(cl.apellido_materno,'')) AS cliente,
                       cl.correo AS cliente_correo, cl.telefono AS cliente_telefono,
                       CONCAT(a.nombre,' ',a.apellido) AS asesor,
                       COALESCE(co.ramo,'autos') AS ramo
                FROM cotizaciones co
                JOIN clientes cl ON cl.id = co.cliente_id
                JOIN agentes  a  ON a.id  = co.agente_id
                WHERE " . implode(' AND ', $where) . $this->sqlEmpresa('co') . "
                ORDER BY co.fecha DESC";

        $stmt = $this->db()->prepare($sql);
        $stmt->execute($this->bindEmpresa($params));
        return $stmt->fetchAll();
    }

    public function contarPorCliente(int $clienteId): int
    {
        $stmt = $this->db()->prepare(
            'SELECT COUNT(*) FROM cotizaciones WHERE cliente_id = :cliente_id'
            . $this->sqlEmpresa()
        );
        $stmt->execute($this->bindEmpresa(['cliente_id' => $clienteId]));
        return (int) $stmt->fetchColumn();
    }

    // ── Folio ─────────────────────────────────────────────────────────────────

    private function generarFolio(int $agenteId, string $ramo, string $cobertura, string $estado = 'N'): string
    {
        $ramoPrefix = match($ramo) {
            'autos'          => 'AUT',
            'vida'           => 'VID',
            'gastos_medicos' => 'GMX',
            'empresas'       => 'EMP',
            default          => 'AUT',
        };
        $cobPrefix = match($cobertura) {
            // Los nombres del catálogo ('Básico', 'Amplio'…) y los históricos
            // ('Básica', 'Amplia'…) dan el mismo prefijo.
            'Básica', 'Básico'       => 'BAS', 'Limitada'    => 'LIM',
            'Amplia', 'Amplio'       => 'AMP', 'Amplia Plus' => 'APL',
            'Amplio Total'           => 'AMT',
            'Premium'                => 'PRM', 'Temporal'    => 'TEM',
            'Entera'                 => 'ENT', 'Dotal'       => 'DOT',
            'Individual'             => 'IND', 'Familiar'    => 'FAM',
            'Empresarial'            => 'EMP',
            'Responsabilidad Civil'  => 'RCI', 'Daños'       => 'DAN',
            'Vida en Grupo'          => 'VGP', 'GMM Colectivo' => 'GMC',
            default                  => 'GEN',
        };

        $anio      = date('y');
        $agenteCod = str_pad((string)$agenteId, 3, '0', STR_PAD_LEFT);

        // Usar MAX del consecutivo existente para este agente+año en lugar de COUNT
        // Evita colisiones cuando hay registros eliminados o intentos fallidos previos
        $stmtMax = $this->db()->prepare(
            "SELECT MAX(CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(folio, '-', 5), '-', -1) AS UNSIGNED))
             FROM cotizaciones
             WHERE agente_id = :agente_id AND YEAR(fecha_creacion) = YEAR(NOW())
               AND folio REGEXP '^[A-Z]+-[A-Z]+-[0-9]+-[0-9]+-[0-9]+-[A-Z]+$'" . $this->sqlEmpresa()
        );
        $stmtMax->execute($this->bindEmpresa(['agente_id' => $agenteId]));
        $maxConsec   = (int)($stmtMax->fetchColumn() ?? 0);
        $consecutivo = $maxConsec + 1;

        // Generar folio y verificar unicidad, incrementando si ya existe.
        // La unicidad es por empresa: cada una lleva su propia numeración.
        $stmtCheck = $this->db()->prepare(
            'SELECT COUNT(*) FROM cotizaciones WHERE folio = :folio' . $this->sqlEmpresa()
        );
        do {
            $folio = "{$ramoPrefix}-{$cobPrefix}-{$anio}-{$agenteCod}-" .
                     str_pad((string)$consecutivo, 4, '0', STR_PAD_LEFT) . '-' . strtoupper($estado);
            $stmtCheck->execute($this->bindEmpresa(['folio' => $folio]));
            if ((int)$stmtCheck->fetchColumn() === 0) break;
            $consecutivo++;
        } while ($consecutivo < 9999);

        return $folio;
    }

    public function generarFolioPublico(int $agenteId, string $ramo, string $cobertura, string $estado = 'N'): string
    {
        return $this->generarFolio($agenteId, $ramo, $cobertura, $estado);
    }

    // ── Métodos de compatibilidad / alias ─────────────────────────────────────

    /** Conteo de aceptadas+pagadas — usado por dash-index.php */
    public function countAceptadas(int $agenteId, ?string $ramo = null): int
    {
        $ramoFilter = $ramo ? 'AND ramo = :ramo' : '';
        $stmt = $this->db()->prepare(
            "SELECT COUNT(*) FROM cotizaciones
             WHERE agente_id = :agente_id
               AND " . self::ventaConcretadaSql('cotizaciones') . " {$ramoFilter}"
            . $this->sqlEmpresa()
        );
        $params = ['agente_id' => $agenteId];
        if ($ramo) { $params['ramo'] = $ramo; }
        $stmt->execute($this->bindEmpresa($params));
        return (int) $stmt->fetchColumn();
    }

    /** Alias de getEvolucionMensual — usado por dash-index.php */
    public function getCotizacionesVsVentasPorMes(int $agenteId, ?string $ramo = null): array
    {
        return $this->getEvolucionMensual($agenteId, $ramo);
    }

    /** Ranking compañías por ventas — usado por reportes/index.php */
    public function getRankingCompanias(int $agenteId, ?string $ramo = null, int $limit = 8): array
    {
        $ramoFilter = $ramo ? 'AND ramo = :ramo' : '';
        $stmt = $this->db()->prepare(
            "SELECT compania,
                    COUNT(*) AS cotizaciones,
                    SUM(" . self::ventaConcretadaSql('cotizaciones') . ") AS aceptadas,
                    SUM(CASE WHEN " . self::ventaConcretadaSql('cotizaciones') . " THEN precio ELSE 0 END) AS ingreso
             FROM cotizaciones
             WHERE agente_id = :agente_id {$ramoFilter}" . $this->sqlEmpresa() . "
             GROUP BY compania
             ORDER BY aceptadas DESC, ingreso DESC
             LIMIT {$limit}"
        );
        $params = ['agente_id' => $agenteId];
        if ($ramo) { $params['ramo'] = $ramo; }
        $stmt->execute($this->bindEmpresa($params));
        return array_map(fn($r) => [
            'compania'     => $r['compania'],
            'cotizaciones' => (int)   $r['cotizaciones'],
            'aceptadas'    => (int)   $r['aceptadas'],
            'ingreso'      => (float) $r['ingreso'],
        ], $stmt->fetchAll());
    }

    /** Coberturas más vendidas — usado por reportes/index.php */
    public function getPorCobertura(int $agenteId, ?string $ramo = null, int $limit = 8): array
    {
        $ramoFilter = $ramo ? 'AND ramo = :ramo' : '';
        $stmt = $this->db()->prepare(
            "SELECT tipo_cobertura AS tipo,
                    COUNT(*) AS total,
                    SUM(" . self::ventaConcretadaSql('cotizaciones') . ") AS ventas,
                    ramo
             FROM cotizaciones
             WHERE agente_id = :agente_id {$ramoFilter}" . $this->sqlEmpresa() . "
             GROUP BY tipo_cobertura, ramo
             ORDER BY ventas DESC, total DESC
             LIMIT {$limit}"
        );
        $params = ['agente_id' => $agenteId];
        if ($ramo) { $params['ramo'] = $ramo; }
        $stmt->execute($this->bindEmpresa($params));
        return array_map(fn($r) => [
            'tipo'   => $r['tipo'],
            'total'  => (int) $r['total'],
            'ventas' => (int) $r['ventas'],
            'ramo'   => $r['ramo'],
        ], $stmt->fetchAll());
    }

    /** Top clientes por valor de ventas cerradas — usado por reportes/index.php */
    public function getTopClientes(int $agenteId, ?string $ramo = null, int $limit = 5): array
    {
        $ramoFilter = $ramo ? 'AND co.ramo = :ramo' : '';
        $stmt = $this->db()->prepare(
            "SELECT CONCAT(cl.nombre,' ',cl.apellido_paterno) AS nombre,
                    COUNT(*) AS ventas,
                    SUM(co.precio) AS valor,
                    cl.ciudad
             FROM cotizaciones co
             JOIN clientes cl ON cl.id = co.cliente_id
             WHERE co.agente_id = :agente_id
               AND " . self::ventaConcretadaSql('co') . " {$ramoFilter}"
            . $this->sqlEmpresa('co') . "
             GROUP BY co.cliente_id, cl.nombre, cl.apellido_paterno, cl.ciudad
             ORDER BY valor DESC
             LIMIT {$limit}"
        );
        $params = ['agente_id' => $agenteId];
        if ($ramo) { $params['ramo'] = $ramo; }
        $stmt->execute($this->bindEmpresa($params));
        return array_map(fn($r) => [
            'nombre' => $r['nombre'],
            'ventas' => (int)   $r['ventas'],
            'valor'  => (float) $r['valor'],
            'ciudad' => $r['ciudad'] ?? '',
        ], $stmt->fetchAll());
    }

    /**
     * Elimina una cotización y sus registros vinculados.
     * Hace DELETE físico para que desaparezca de todas las vistas sin
     * necesidad de agregar filtros eliminado_en en cada query existente.
     */
    public function eliminar(int $id, int $agenteId): bool
    {
        $db = $this->db();

        // Verificar existencia (el coordinador puede borrar cualquier cotización, 
        // el asesor solo las suyas; si agente_id = 0 se omite el filtro)
        $checkSql = $agenteId > 0
            ? 'SELECT agente_id FROM cotizaciones WHERE id = :id AND agente_id = :agente_id'
            : 'SELECT agente_id FROM cotizaciones WHERE id = :id';
        $checkParams = ['id' => $id];
        if ($agenteId > 0) { $checkParams['agente_id'] = $agenteId; }
        $st = $db->prepare($checkSql . $this->sqlEmpresa());
        $st->execute($this->bindEmpresa($checkParams));
        if (!$st->fetch()) {
            return false;
        }

        // Soft-delete de archivos vinculados (para no perder evidencia documental)
        try {
            $db->prepare(
                'UPDATE cotizacion_archivos SET eliminado_en = NOW()
                 WHERE cotizacion_id = :id AND eliminado_en IS NULL' . $this->sqlEmpresa()
            )->execute($this->bindEmpresa(['id' => $id]));
        } catch (\Throwable $e) { error_log('[CotizacionModel:1100] ' . $e->getMessage()); }

        // Borrar registros relacionados sin soft-delete
        foreach (['cotizacion_detalles', 'cotizacion_pagos'] as $tabla) {
            try {
                $db->prepare("DELETE FROM {$tabla} WHERE cotizacion_id = :id" . $this->sqlEmpresa())
                   ->execute($this->bindEmpresa(['id' => $id]));
            } catch (\Throwable $e) { error_log('[CotizacionModel:1107] ' . $e->getMessage()); }
        }

        // Borrar la cotización (sin filtro de agente para que coordinador pueda borrar cualquiera)
        $stmt = $db->prepare('DELETE FROM cotizaciones WHERE id = :id' . $this->sqlEmpresa());
        $stmt->execute($this->bindEmpresa(['id' => $id]));
        return $stmt->rowCount() > 0;
    }

    /** Cotizaciones próximas a vencer */
    public function getPorVencer(int $agenteId, int $dias = 30): array
    {
        $stmt = $this->db()->prepare(
            "SELECT co.id, co.folio, co.ramo, co.compania, co.estado,
                    co.fecha_fin_vigencia,
                    DATEDIFF(co.fecha_fin_vigencia, CURDATE()) AS dias_restantes,
                    CONCAT(cl.nombre,' ',cl.apellido_paterno) AS cliente_nombre,
                    cl.telefono AS cliente_telefono
             FROM cotizaciones co
             JOIN clientes cl ON cl.id = co.cliente_id
             WHERE co.agente_id = :agente_id
               AND co.fecha_fin_vigencia IS NOT NULL
               AND " . self::ventaConcretadaSql('co') . "
               AND DATEDIFF(co.fecha_fin_vigencia, CURDATE()) BETWEEN 0 AND :dias"
            . $this->sqlEmpresa('co') . "
             ORDER BY co.fecha_fin_vigencia ASC"
        );
        $stmt->execute($this->bindEmpresa(['agente_id' => $agenteId, 'dias' => $dias]));
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    // ▶ NUEVO PARCHE I4: Forzar estado de cotización sin eliminar
    public function forzarEstado(int $id, string $estado, string $emisionEstado): bool {
        $ok = ['pendiente', 'en_proceso', 'emitida', 'rechazado', 'pagado']; // ← también fix del Bug 2
        if (!in_array($emisionEstado, $ok, true)) return false;
        // :estado va dos veces con nombres distintos: PDO no admite repetir
        // un placeholder con nombre dentro de la misma sentencia.
        return $this->db()->prepare(
            'UPDATE cotizaciones SET estado=:estado, emision_estado=:emision_estado,
             estado_pago = IF(:estado2 = \'pagado\', \'confirmado\', \'pendiente\')
             WHERE id=:id' . $this->sqlEmpresa()
        )->execute($this->bindEmpresa([
            'estado'         => $estado,
            'emision_estado' => $emisionEstado,
            'estado2'        => $estado,
            'id'             => $id,
        ]));
    }
}