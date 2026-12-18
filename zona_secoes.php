<?php
// ------------------------------------------------------------
// zona_secoes.php
// Lista as seções eleitorais de uma zona (ou busca de locais),
// exibindo nome do local, endereço, bairro, CEP, município e votos.
// ------------------------------------------------------------
require_once __DIR__ . '/conn_eleicoes.php';
require_once __DIR__ . '/auth.php';
date_default_timezone_set('America/Sao_Paulo');

$pdo = new PDO(
    "mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4",
    $DB_USER,
    $DB_PASS,
    [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]
);
$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_general_ci");

function fmtZona3($n) {
    return str_pad((string)(int)$n, 3, '0', STR_PAD_LEFT);
}

$COLL = 'utf8mb4_general_ci';

// ============================================================
// USUÁRIO LOGADO
// ============================================================
$__u = usuarioLogado();
$__perfil = $__u['perfil'] ?? 'consulta';
$__rotuloPerfil = function_exists('rotuloPerfil') ? rotuloPerfil($__perfil) : strtoupper($__perfil);
$__classePerfil = function_exists('classePerfil') ? classePerfil($__perfil) : ('perfil-' . $__perfil);

// ============================================================
// DETECÇÃO DE COLUNAS DE secoes_enderecos E votos
// ============================================================
$colsSec   = [];
$temSecEnd = false;
try {
    foreach ($pdo->query("SHOW COLUMNS FROM secoes_enderecos") as $c) {
        $colsSec[] = $c['Field'];
    }
    $temSecEnd = true;
} catch (Exception $e) {
    $temSecEnd = false;
}

$COL_SEC_ENDERECO = null;
$COL_SEC_BAIRRO   = null;
$COL_SEC_CEP      = null;
$COL_SEC_LOCAL    = null;
$COL_SEC_MUN      = null;
$COL_SEC_LAT      = null;
$COL_SEC_LNG      = null;

if ($temSecEnd) {
    foreach (['nomeLocal', 'local', 'localVotacao', 'nome_local', 'escola'] as $cand) {
        if (in_array($cand, $colsSec, true)) { $COL_SEC_LOCAL = $cand; break; }
    }
    foreach (['endereco', 'endereco_tse', 'logradouro', 'nomeEndereco', 'enderecoSecao'] as $cand) {
        if (in_array($cand, $colsSec, true)) { $COL_SEC_ENDERECO = $cand; break; }
    }
    foreach (['bairro', 'nomeBairro', 'bairroSecao'] as $cand) {
        if (in_array($cand, $colsSec, true)) { $COL_SEC_BAIRRO = $cand; break; }
    }
    foreach (['cep', 'CEP', 'cepSecao'] as $cand) {
        if (in_array($cand, $colsSec, true)) { $COL_SEC_CEP = $cand; break; }
    }
    foreach (['nomeMunicipio', 'municipio', 'cidade'] as $cand) {
        if (in_array($cand, $colsSec, true)) { $COL_SEC_MUN = $cand; break; }
    }
    foreach (['latitude', 'lat'] as $cand) {
        if (in_array($cand, $colsSec, true)) { $COL_SEC_LAT = $cand; break; }
    }
    foreach (['longitude', 'lng', 'lon'] as $cand) {
        if (in_array($cand, $colsSec, true)) { $COL_SEC_LNG = $cand; break; }
    }
}

$colsVotos = [];
try {
    $colsVotos = $pdo->query("SHOW COLUMNS FROM votos")->fetchAll(PDO::FETCH_COLUMN);
} catch (Exception $e) {
    $colsVotos = [];
}
$temLocalEmVotos = in_array('nomeLocal', $colsVotos, true);

// ============================================================
// FILTROS RECEBIDOS
// ============================================================
$zona        = trim((string)($_GET['zona']        ?? ''));
$ano         = trim((string)($_GET['ano']         ?? ''));
$municipio   = trim((string)($_GET['municipio']   ?? ''));
$candidato   = trim((string)($_GET['candidato']   ?? ''));
$localFiltro = trim((string)($_GET['local']       ?? ''));
$buscaLocal  = trim((string)($_GET['busca_local'] ?? ''));
$ordem       = $_GET['ordem'] ?? 'secao';

if (!in_array($ordem, ['secao', 'local', 'votos', 'municipio'], true)) {
    $ordem = 'secao';
}

// ============================================================
// DADOS DE CABEÇALHO DA ZONA (SE HOUVER ZONA SELECIONADA)
// ============================================================
$infoZona = null;
if ($zona !== '' && (int)$zona > 0) {
    try {
        $stmtZ = $pdo->prepare("SELECT * FROM zonas_enderecos WHERE numeroZona = :z LIMIT 1");
        $stmtZ->execute([':z' => (int)$zona]);
        $infoZona = $stmtZ->fetch() ?: null;
    } catch (Exception $e) {
        $infoZona = null;
    }
}

// ============================================================
// LISTAS PARA SELECTS (ZONAS, ANOS, MUNICÍPIOS, CANDIDATOS, LOCAIS)
// ============================================================
$zonasLista = $pdo->query("
    SELECT DISTINCT v.numeroZona,
           GROUP_CONCAT(DISTINCT v.nomeMunicipio ORDER BY v.nomeMunicipio SEPARATOR ' • ') AS municipios
      FROM votos v
     WHERE v.numeroZona IS NOT NULL AND v.numeroZona > 0
     GROUP BY v.numeroZona
     ORDER BY v.numeroZona ASC
")->fetchAll();

$anosLista = $pdo->query(
    "SELECT DISTINCT ano FROM votos WHERE ano > 0 ORDER BY ano DESC"
)->fetchAll(PDO::FETCH_COLUMN);

$municipiosLista = $pdo->query(
    "SELECT DISTINCT nomeMunicipio FROM votos
      WHERE nomeMunicipio IS NOT NULL AND nomeMunicipio <> ''
      ORDER BY nomeMunicipio"
)->fetchAll(PDO::FETCH_COLUMN);

if ($ano !== '' && (int)$ano > 0) {
    $stmtCand = $pdo->prepare(
        "SELECT DISTINCT nomeCandidatoResp FROM votos
          WHERE ano = :ano AND nomeCandidatoResp <> ''
          ORDER BY nomeCandidatoResp"
    );
    $stmtCand->execute([':ano' => (int)$ano]);
    $candidatosLista = $stmtCand->fetchAll(PDO::FETCH_COLUMN);
} else {
    $candidatosLista = $pdo->query(
        "SELECT DISTINCT nomeCandidatoResp FROM votos
          WHERE nomeCandidatoResp <> ''
          ORDER BY nomeCandidatoResp"
    )->fetchAll(PDO::FETCH_COLUMN);
}

// Lista de Locais de Votação (filtrada pela zona/município se selecionados)
$locaisLista = [];
if ($temSecEnd && $COL_SEC_LOCAL !== null) {
    $wLoc = ["`$COL_SEC_LOCAL` IS NOT NULL", "TRIM(`$COL_SEC_LOCAL`) <> ''"];
    $pLoc = [];
    if ($zona !== '' && (int)$zona > 0) {
        $wLoc[] = "numeroZona = :z";
        $pLoc[':z'] = (int)$zona;
    }
    if ($municipio !== '' && $COL_SEC_MUN !== null) {
        $wLoc[] = "`$COL_SEC_MUN` COLLATE $COLL = :m COLLATE $COLL";
        $pLoc[':m'] = $municipio;
    }
    $sqlLoc = "SELECT DISTINCT TRIM(`$COL_SEC_LOCAL`) COLLATE $COLL AS loc
                 FROM secoes_enderecos
                WHERE " . implode(' AND ', $wLoc) . "
                ORDER BY loc ASC";
    $stmtLoc = $pdo->prepare($sqlLoc);
    $stmtLoc->execute($pLoc);
    $locaisLista = $stmtLoc->fetchAll(PDO::FETCH_COLUMN);
}

// ============================================================
// EXPRESSÕES DINÂMICAS DAS COLUNAS DE LOCAL E ENDEREÇO (COM COLLATE)
// ============================================================
$exprLocal = 'NULL';
if ($temSecEnd && $COL_SEC_LOCAL !== null && $temLocalEmVotos) {
    $exprLocal = "COALESCE(
        NULLIF(TRIM(MAX(se.`$COL_SEC_LOCAL`)) COLLATE $COLL, ''),
        NULLIF(TRIM(MAX(v.nomeLocal)) COLLATE $COLL, '')
    )";
} elseif ($temSecEnd && $COL_SEC_LOCAL !== null) {
    $exprLocal = "NULLIF(TRIM(MAX(se.`$COL_SEC_LOCAL`)) COLLATE $COLL, '')";
} elseif ($temLocalEmVotos) {
    $exprLocal = "NULLIF(TRIM(MAX(v.nomeLocal)) COLLATE $COLL, '')";
}

$exprEndereco = ($temSecEnd && $COL_SEC_ENDERECO !== null)
    ? "NULLIF(TRIM(MAX(se.`$COL_SEC_ENDERECO`)) COLLATE $COLL, '')"
    : "NULL";

$exprBairro = ($temSecEnd && $COL_SEC_BAIRRO !== null)
    ? "NULLIF(TRIM(MAX(se.`$COL_SEC_BAIRRO`)) COLLATE $COLL, '')"
    : "NULL";

$exprCep = ($temSecEnd && $COL_SEC_CEP !== null)
    ? "NULLIF(TRIM(MAX(se.`$COL_SEC_CEP`)) COLLATE $COLL, '')"
    : "NULL";

$exprLat = ($temSecEnd && $COL_SEC_LAT !== null)
    ? "MAX(se.`$COL_SEC_LAT`)"
    : "NULL";

$exprLng = ($temSecEnd && $COL_SEC_LNG !== null)
    ? "MAX(se.`$COL_SEC_LNG`)"
    : "NULL";

// ============================================================
// MONTA CONSULTA DAS SEÇÕES
// ============================================================
$temCriterioBusca = ($zona !== '' && (int)$zona > 0)
                 || ($localFiltro !== '')
                 || ($buscaLocal !== '')
                 || ($municipio !== '');

$secoes = [];
$totalSecoes = 0;
$totalVotos  = 0;
$maxVotosSec = 0;
$locaisUnicos = [];

if ($temCriterioBusca) {
    $whereV  = [];
    $paramsV = [];

    if ($zona !== '' && (int)$zona > 0) {
        $whereV[]       = "v.numeroZona = :zona";
        $paramsV[':zona'] = (int)$zona;
    }
    if ($ano !== '' && (int)$ano > 0) {
        $whereV[]      = "v.ano = :ano";
        $paramsV[':ano'] = (int)$ano;
    }
    if ($municipio !== '') {
        $whereV[]      = "v.nomeMunicipio COLLATE $COLL = :mun COLLATE $COLL";
        $paramsV[':mun'] = $municipio;
    }
    if ($candidato !== '') {
        $whereV[]       = "v.nomeCandidatoResp COLLATE $COLL = :cand COLLATE $COLL";
        $paramsV[':cand'] = $candidato;
    }

    // Filtro exato por Local selecionado no Select2
    if ($localFiltro !== '') {
        if ($temSecEnd && $COL_SEC_LOCAL !== null && $temLocalEmVotos) {
            $whereV[] = "(TRIM(se.`$COL_SEC_LOCAL`) COLLATE $COLL = :loc_exato COLLATE $COLL OR TRIM(v.nomeLocal) COLLATE $COLL = :loc_exato COLLATE $COLL)";
        } elseif ($temSecEnd && $COL_SEC_LOCAL !== null) {
            $whereV[] = "TRIM(se.`$COL_SEC_LOCAL`) COLLATE $COLL = :loc_exato COLLATE $COLL";
        } elseif ($temLocalEmVotos) {
            $whereV[] = "TRIM(v.nomeLocal) COLLATE $COLL = :loc_exato COLLATE $COLL";
        }
        $paramsV[':loc_exato'] = $localFiltro;
    }

    // Busca textual por local, endereço, bairro ou número da seção
    if ($buscaLocal !== '') {
        $condBusca = ["CAST(v.numeroSecao AS CHAR) COLLATE $COLL LIKE :busca COLLATE $COLL"];
        if ($temSecEnd && $COL_SEC_LOCAL !== null) {
            $condBusca[] = "se.`$COL_SEC_LOCAL` COLLATE $COLL LIKE :busca COLLATE $COLL";
        }
        if ($temLocalEmVotos) {
            $condBusca[] = "v.nomeLocal COLLATE $COLL LIKE :busca COLLATE $COLL";
        }
        if ($temSecEnd && $COL_SEC_ENDERECO !== null) {
            $condBusca[] = "se.`$COL_SEC_ENDERECO` COLLATE $COLL LIKE :busca COLLATE $COLL";
        }
        if ($temSecEnd && $COL_SEC_BAIRRO !== null) {
            $condBusca[] = "se.`$COL_SEC_BAIRRO` COLLATE $COLL LIKE :busca COLLATE $COLL";
        }
        $whereV[] = '(' . implode(' OR ', $condBusca) . ')';
        $paramsV[':busca'] = '%' . $buscaLocal . '%';
    }

    $sqlWhereV = $whereV ? ('WHERE ' . implode(' AND ', $whereV)) : '';

    $joinSecEnd = '';
    if ($temSecEnd) {
        $joinSecEnd = "LEFT JOIN secoes_enderecos se
                              ON se.numeroZona  = v.numeroZona
                             AND se.numeroSecao = v.numeroSecao";
        if ($COL_SEC_MUN !== null) {
            $joinSecEnd .= " AND (
                se.`$COL_SEC_MUN` IS NULL
                OR se.`$COL_SEC_MUN` = ''
                OR se.`$COL_SEC_MUN` COLLATE $COLL = v.nomeMunicipio COLLATE $COLL
            )";
        }
    }

    switch ($ordem) {
        case 'local':
            $orderSql = "ORDER BY COALESCE(nome_local, 'ZZZZ') COLLATE $COLL ASC, v.numeroZona ASC, v.numeroSecao ASC";
            break;
        case 'votos':
            $orderSql = "ORDER BY total_votos DESC, v.numeroZona ASC, v.numeroSecao ASC";
            break;
        case 'municipio':
            $orderSql = "ORDER BY v.nomeMunicipio COLLATE $COLL ASC, v.numeroZona ASC, v.numeroSecao ASC";
            break;
        case 'secao':
        default:
            $orderSql = "ORDER BY v.numeroZona ASC, v.numeroSecao ASC, v.nomeMunicipio COLLATE $COLL ASC";
            break;
    }

    $sql = "
        SELECT
            v.numeroZona,
            v.numeroSecao,
            v.nomeMunicipio,
            COALESCE(SUM(v.qtdVotos), 0) AS total_votos,
            $exprLocal    AS nome_local,
            $exprEndereco AS endereco_local,
            $exprBairro   AS bairro_local,
            $exprCep      AS cep_local,
            $exprLat      AS latitude,
            $exprLng      AS longitude
        FROM votos v
        $joinSecEnd
        $sqlWhereV
        GROUP BY v.numeroZona, v.numeroSecao, v.nomeMunicipio
        $orderSql
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($paramsV);
    $secoes = $stmt->fetchAll();

    $totalSecoes = count($secoes);
    foreach ($secoes as $s) {
        $v = (int)$s['total_votos'];
        $totalVotos += $v;
        if ($v > $maxVotosSec) $maxVotosSec = $v;

        $loc = trim((string)($s['nome_local'] ?? ''));
        if ($loc !== '') {
            $locaisUnicos[$loc] = true;
        }
    }
}

$urlVoltarZonas = 'zonas_lista.php?' . http_build_query(array_filter([
    'ano'       => $ano,
    'municipio' => $municipio,
    'candidato' => $candidato,
], fn($v) => $v !== ''));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>Seções e Locais de Votação<?= $zona !== '' ? ' — Zona ' . fmtZona3($zona) : '' ?></title>

<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />

<style>
    * { box-sizing: border-box; }
    body { font-family: Arial, sans-serif; margin: 20px; background:#f7f7f7; color:#333; }
    h1 { color:#333; margin: 0 0 6px; font-size: 24px; }
    h2 { margin-top: 24px; margin-bottom: 12px; font-size: 18px; }

    .topo-acoes {
        display:flex; justify-content:space-between; align-items:center;
        flex-wrap:wrap; gap:10px; margin-bottom:14px;
    }
    .link-voltar { color:#0069d9; text-decoration:none; font-size:14px; margin-right:14px; }
    .link-voltar:hover { text-decoration:underline; }

    /* Barra usuário */
    .barra-usuario {
        background:#fff; padding:10px 16px; border-radius:6px;
        box-shadow:0 1px 3px rgba(0,0,0,.08);
        display:flex; align-items:center; gap:12px; flex-wrap:wrap;
        font-size:13.5px; margin-bottom:16px;
        border-left:5px solid #17a2b8;
    }
    .perfil-tag {
        font-size:10px; padding:2px 8px; border-radius:8px;
        font-weight:bold; letter-spacing:.5px;
        background:#e6f0fa; color:#0069d9;
    }

    /* Card de Busca de Locais e Filtros */
    .card-busca {
        background:#fff; padding:16px 18px; border-radius:8px;
        box-shadow:0 1px 4px rgba(0,0,0,.1); margin-bottom:20px;
        border-top: 4px solid #17a2b8;
    }
    .card-busca-titulo {
        font-size: 14px; font-weight: bold; color: #0f4c5c;
        margin-bottom: 12px; display: flex; align-items: center; gap: 6px;
    }
    .filtros-grid {
        display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px;
    }
    .campo {
        display: flex; flex-direction: column; gap: 4px;
    }
    .campo label {
        font-weight: bold; font-size: 12.5px; color: #444;
    }
    .campo input[type="text"],
    .campo select {
        height: 36px; padding: 6px 10px; border-radius: 4px;
        border: 1px solid #ccc; font-size: 14px; font-family: inherit;
        background: #fff;
    }
    .campo.busca-texto { min-width: 280px; flex: 1; max-width: 420px; }

    /* Select2 */
    .select2-container--default .select2-selection--single {
        height: 36px; padding: 3px 6px;
        border: 1px solid #ccc; border-radius: 4px; background:#fff;
    }
    .select2-container--default .select2-selection--single .select2-selection__rendered {
        line-height: 28px; color:#333;
    }
    .select2-container--default .select2-selection--single .select2-selection__arrow { height: 34px; }
    #zona + .select2-container      { min-width: 220px; max-width: 320px; }
    #local + .select2-container     { min-width: 280px; max-width: 420px; }
    #municipio + .select2-container { min-width: 190px; max-width: 260px; }
    #candidato + .select2-container { min-width: 220px; max-width: 320px; }
    #ano + .select2-container       { min-width: 110px; }

    .botoes-filtro {
        display: flex; gap: 8px; align-items: center;
    }
    .btn {
        height: 36px; padding: 0 15px; border-radius: 4px; border: none;
        cursor: pointer; font-size: 14px; font-weight: bold;
        text-decoration: none; display: inline-flex; align-items: center; gap: 6px;
    }
    .btn-azul  { background:#0069d9; color:#fff; }
    .btn-azul:hover  { background:#0053b3; }
    .btn-cinza { background:#6c757d; color:#fff; }
    .btn-cinza:hover { background:#5a6268; }
    .btn-print { background:#fff; color:#333; border:1px solid #ccc; }
    .btn-print:hover { background:#f1f3f5; }

    /* Card Sede da Zona */
    .card-zona-sede {
        background:#fff; padding:12px 16px; border-radius:8px;
        box-shadow:0 1px 3px rgba(0,0,0,.08); margin-bottom:18px;
        border-left:5px solid #0069d9; font-size:13.5px;
    }
    .zona-tag {
        display:inline-block; background:#0069d9; color:#fff;
        padding:3px 11px; border-radius:12px; font-weight:bold; font-size:14px;
        font-family: monospace; letter-spacing:1px;
    }
    .secao-tag {
        display:inline-block; background:#17a2b8; color:#fff;
        padding:3px 10px; border-radius:10px; font-weight:bold; font-size:13px;
        font-family: monospace;
    }

    /* KPIs */
    .kpis { display:flex; gap:15px; flex-wrap:wrap; margin-bottom:20px; }
    .kpi {
        background:#fff; border-radius:8px; padding:14px 20px;
        box-shadow:0 1px 3px rgba(0,0,0,.1); min-width:175px;
        border-left:5px solid #0069d9;
    }
    .kpi .rotulo { font-size:11px; text-transform:uppercase; color:#666; letter-spacing:1px; }
    .kpi .valor  { font-size:24px; font-weight:bold; color:#0069d9; margin-top:2px; }
    .kpi .sub    { font-size:11px; color:#888; margin-top:2px; }
    .kpi.teal    { border-left-color:#17a2b8; } .kpi.teal .valor   { color:#17a2b8; }
    .kpi.roxo    { border-left-color:#6f42c1; } .kpi.roxo .valor   { color:#6f42c1; }
    .kpi.verde   { border-left-color:#28a745; } .kpi.verde .valor  { color:#28a745; }

    /* Tabela */
    table { border-collapse: collapse; width:100%; background:#fff; margin-bottom:15px; box-shadow:0 1px 3px rgba(0,0,0,.06); }
    th, td { border:1px solid #ddd; padding:9px 10px; text-align:left; vertical-align:top; font-size:13.5px; }
    th { background:#0069d9; color:#fff; font-size:12.5px; text-transform:uppercase; letter-spacing:.4px; }
    tr:nth-child(even) { background:#f8fafc; }
    tr:hover { background:#eef6ff; }
    tfoot td { font-weight:bold; background:#e6f0fa; }
    .num { text-align:right; white-space:nowrap; }
    .centro { text-align:center; }

    .local-nome { font-weight:bold; color:#0f172a; font-size:14px; }
    .local-vazio { color:#b94a48; font-style:italic; font-size:12.5px; }
    .end-texto { color:#475569; font-size:13px; line-height:1.4; }
    .end-detalhe { color:#64748b; font-size:12px; }
    .coord { font-family: monospace; font-size:12px; white-space:nowrap; color:#555; }

    .barra {
        background:#e6f0fa; border-radius:4px; height:10px; overflow:hidden;
        display:inline-block; width:90px; vertical-align:middle; margin-left:6px;
    }
    .barra > span { display:block; height:100%; background:#17a2b8; }

    .aviso {
        background:#fff3cd; border-left:5px solid #ffc107;
        padding:13px 16px; border-radius:6px; margin-bottom:20px; font-size:14px;
    }
    .aviso.info {
        background:#e8f4f8; border-left-color:#17a2b8; color:#0c5460;
    }

    @media print {
        .no-print { display:none !important; }
        body { margin:0; background:#fff; }
        th { background:#333 !important; color:#fff !important; -webkit-print-color-adjust:exact; }
    }
</style>
</head>
<body>

<div class="topo-acoes no-print">
    <div>
        <a href="<?= htmlspecialchars($urlVoltarZonas) ?>" class="link-voltar">&larr; Voltar para lista de zonas</a>
        <a href="consultar.php" class="link-voltar">🏠 Início / Consulta</a>
    </div>
    <?php if ($secoes): ?>
        <button type="button" class="btn btn-print" onclick="window.print()">🖨️ Imprimir / PDF</button>
    <?php endif; ?>
</div>

<div class="barra-usuario no-print">
    <span>👤 <strong><?= htmlspecialchars($__u['nome'] ?? '—') ?></strong></span>
    <span class="perfil-tag <?= htmlspecialchars($__classePerfil) ?>"><?= htmlspecialchars($__rotuloPerfil) ?></span>
    <?php if ($zona !== '' && (int)$zona > 0): ?>
        <span>Zona selecionada: <span class="zona-tag"><?= fmtZona3($zona) ?></span></span>
    <?php endif; ?>
</div>

<h1>🏫 Seções e Locais de Votação<?= ($zona !== '' && (int)$zona > 0) ? ' — Zona ' . fmtZona3($zona) : '' ?></h1>
<div style="color:#666; font-size:13px; margin-bottom:16px;">
    Consulte os locais de votação (escolas/prédios), endereços completos e votação apurada por seção eleitoral.
</div>

<!-- ============================================================
     BUSCA DE LOCAIS E FILTROS NO INÍCIO DA PÁGINA
     ============================================================ -->
<form method="get" action="zona_secoes.php" class="card-busca no-print" id="form-secoes">
    <div class="card-busca-titulo">🔎 Buscar Locais de Votação e Filtrar Seções</div>

    <div class="filtros-grid">
        <div class="campo busca-texto">
            <label for="busca_local">Buscar local, endereço, bairro ou nº seção:</label>
            <input type="text" name="busca_local" id="busca_local"
                   placeholder="Ex.: Escola Estadual, Boa Viagem, Rua..., 0145"
                   value="<?= htmlspecialchars($buscaLocal) ?>">
        </div>

        <?php if (!empty($locaisLista)): ?>
        <div class="campo">
            <label for="local">Local de votação:</label>
            <select name="local" id="local">
                <option value="">Todos os locais</option>
                <?php foreach ($locaisLista as $locItem): ?>
                    <option value="<?= htmlspecialchars($locItem) ?>" <?= $locItem === $localFiltro ? 'selected' : '' ?>>
                        <?= htmlspecialchars($locItem) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>

        <div class="campo">
            <label for="zona">Zona Eleitoral:</label>
            <select name="zona" id="zona">
                <option value="">Todas as zonas</option>
                <?php foreach ($zonasLista as $zItem):
                    $zNum = (int)$zItem['numeroZona'];
                ?>
                    <option value="<?= $zNum ?>" <?= ((string)$zNum === (string)$zona) ? 'selected' : '' ?>>
                        Zona <?= fmtZona3($zNum) ?> — <?= htmlspecialchars((string)$zItem['municipios']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="campo">
            <label for="municipio">Município:</label>
            <select name="municipio" id="municipio">
                <option value="">Todos</option>
                <?php foreach ($municipiosLista as $m): ?>
                    <option value="<?= htmlspecialchars($m) ?>" <?= $m === $municipio ? 'selected' : '' ?>>
                        <?= htmlspecialchars($m) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="campo">
            <label for="ano">Ano:</label>
            <select name="ano" id="ano">
                <option value="">Todos</option>
                <?php foreach ($anosLista as $a): ?>
                    <option value="<?= (int)$a ?>" <?= ((string)$a === (string)$ano) ? 'selected' : '' ?>>
                        <?= (int)$a ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="campo">
            <label for="candidato">Candidato:</label>
            <select name="candidato" id="candidato">
                <option value="">Todos</option>
                <?php foreach ($candidatosLista as $c): ?>
                    <option value="<?= htmlspecialchars($c) ?>" <?= $c === $candidato ? 'selected' : '' ?>>
                        <?= htmlspecialchars($c) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="campo">
            <label for="ordem">Ordenar por:</label>
            <select name="ordem" id="ordem">
                <option value="secao"     <?= $ordem === 'secao'     ? 'selected' : '' ?>>Nº da Seção</option>
                <option value="local"     <?= $ordem === 'local'     ? 'selected' : '' ?>>Nome do Local (A-Z)</option>
                <option value="votos"     <?= $ordem === 'votos'     ? 'selected' : '' ?>>Mais Votos</option>
                <option value="municipio" <?= $ordem === 'municipio' ? 'selected' : '' ?>>Município</option>
            </select>
        </div>

        <div class="botoes-filtro">
            <button type="submit" class="btn btn-azul">🔎 Buscar</button>
            <a href="zona_secoes.php<?= ($zona !== '' && (int)$zona > 0) ? '?zona=' . (int)$zona : '' ?>" class="btn btn-cinza">Limpar</a>
        </div>
    </div>
</form>

<?php if ($infoZona): ?>
<div class="card-zona-sede">
    <strong>Sede da Zona <?= fmtZona3($zona) ?>:</strong>
    <?= htmlspecialchars((string)($infoZona['endereco_tse'] ?? 'Endereço não informado')) ?>
    <?php if (!empty($infoZona['bairro'])): ?>
        — <?= htmlspecialchars((string)$infoZona['bairro']) ?>
    <?php endif; ?>
    <?php if (!empty($infoZona['nomeMunicipio'])): ?>
        (<?= htmlspecialchars((string)$infoZona['nomeMunicipio']) ?>)
    <?php endif; ?>
    <?php if (!empty($infoZona['cep'])): ?>
        · CEP: <?= htmlspecialchars((string)$infoZona['cep']) ?>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!$temCriterioBusca): ?>

    <div class="aviso info">
        ℹ️ Digite o <strong>nome do local</strong>, <strong>endereço</strong> ou selecione uma <strong>Zona Eleitoral</strong> acima para listar as seções.
    </div>

<?php elseif (!$secoes): ?>

    <div class="aviso">
        Nenhuma seção ou local de votação encontrado para os filtros informados.
    </div>

<?php else: ?>

    <!-- KPIs -->
    <div class="kpis">
        <div class="kpi teal">
            <div class="rotulo">Seções encontradas</div>
            <div class="valor"><?= number_format($totalSecoes, 0, ',', '.') ?></div>
        </div>

        <div class="kpi roxo">
            <div class="rotulo">Locais de votação</div>
            <div class="valor"><?= number_format(count($locaisUnicos), 0, ',', '.') ?></div>
            <div class="sub">escolas / prédios identificados</div>
        </div>

        <div class="kpi verde">
            <div class="rotulo">Total de votos</div>
            <div class="valor"><?= number_format($totalVotos, 0, ',', '.') ?></div>
        </div>

        <div class="kpi">
            <div class="rotulo">Média votos / seção</div>
            <div class="valor"><?= number_format($totalSecoes > 0 ? ($totalVotos / $totalSecoes) : 0, 1, ',', '.') ?></div>
        </div>
    </div>

    <!-- Tabela de Seções e Locais -->
    <h2>Seções eleitorais e locais de votação</h2>
    <table>
        <thead>
            <tr>
                <th style="width:45px;">#</th>
                <th style="width:75px;">Zona</th>
                <th style="width:85px;">Seção</th>
                <th>Local de Votação</th>
                <th>Endereço / Bairro / CEP</th>
                <th>Município</th>
                <th style="width:155px;">Coordenadas</th>
                <th class="num" style="width:95px;">Votos</th>
                <th class="num" style="width:135px;">% na lista</th>
            </tr>
        </thead>
        <tbody>
            <?php $i = 1; foreach ($secoes as $s):
                $votosSec = (int)$s['total_votos'];
                $pct      = $totalVotos > 0 ? ($votosSec / $totalVotos) * 100 : 0;
                $largura  = $maxVotosSec > 0 ? ($votosSec / $maxVotosSec) * 100 : 0;

                $nomeLoc  = trim((string)($s['nome_local'] ?? ''));
                $endLoc   = trim((string)($s['endereco_local'] ?? ''));
                $bairro   = trim((string)($s['bairro_local'] ?? ''));
                $cep      = trim((string)($s['cep_local'] ?? ''));
                $temCoord = !empty($s['latitude']) && !empty($s['longitude']);
            ?>
                <tr>
                    <td><?= $i++ ?></td>
                    <td>
                        <span class="zona-tag"><?= fmtZona3($s['numeroZona']) ?></span>
                    </td>
                    <td>
                        <span class="secao-tag"><?= htmlspecialchars((string)$s['numeroSecao']) ?></span>
                    </td>
                    <td>
                        <?php if ($nomeLoc !== ''): ?>
                            <div class="local-nome">🏫 <?= htmlspecialchars($nomeLoc) ?></div>
                        <?php else: ?>
                            <span class="local-vazio">Local não informado</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($endLoc !== '' || $bairro !== '' || $cep !== ''): ?>
                            <div class="end-texto">
                                <?= $endLoc !== '' ? htmlspecialchars($endLoc) : '<span class="local-vazio">Logradouro não informado</span>' ?>
                            </div>
                            <?php if ($bairro !== '' || $cep !== ''): ?>
                                <div class="end-detalhe">
                                    <?= $bairro !== '' ? 'Bairro: ' . htmlspecialchars($bairro) : '' ?>
                                    <?= ($bairro !== '' && $cep !== '') ? ' · ' : '' ?>
                                    <?= $cep !== '' ? 'CEP: ' . htmlspecialchars($cep) : '' ?>
                                </div>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="local-vazio">Endereço não cadastrado</span>
                        <?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars((string)$s['nomeMunicipio']) ?></td>
                    <td class="coord">
                        <?php if ($temCoord): ?>
                            <?= number_format((float)$s['latitude'], 6, '.', '') ?>,
                            <?= number_format((float)$s['longitude'], 6, '.', '') ?>
                        <?php else: ?>
                            <span style="color:#999; font-style:italic; font-family:Arial,sans-serif;">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="num"><strong><?= number_format($votosSec, 0, ',', '.') ?></strong></td>
                    <td class="num">
                        <?= number_format($pct, 2, ',', '.') ?>%
                        <span class="barra">
                            <span style="width:<?= number_format($largura, 2, '.', '') ?>%;"></span>
                        </span>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="7">Total (<?= number_format($totalSecoes, 0, ',', '.') ?> seção(ões))</td>
                <td class="num"><?= number_format($totalVotos, 0, ',', '.') ?></td>
                <td class="num">100,00%</td>
            </tr>
        </tfoot>
    </table>

<?php endif; ?>

<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/i18n/pt-BR.js"></script>
<script>
(function () {
    if (typeof jQuery === 'undefined' || typeof jQuery.fn.select2 === 'undefined') return;

    function removerAcentos(s) {
        return s.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }
    function matcherSemAcento(params, data) {
        if (jQuery.trim(params.term) === '') return data;
        const termo = removerAcentos(params.term.toLowerCase());
        const texto = removerAcentos((data.text || '').toLowerCase());
        return texto.indexOf(termo) > -1 ? data : null;
    }

    function initSel($el, placeholder) {
        if (!$el || !$el.length) return;
        $el.select2({
            language: 'pt-BR',
            placeholder: placeholder,
            allowClear: true,
            width: 'resolve',
            matcher: matcherSemAcento
        });
    }

    initSel(jQuery('#local'),     'Selecionar local de votação...');
    initSel(jQuery('#zona'),      'Selecionar zona...');
    initSel(jQuery('#municipio'), 'Todos os municípios');
    initSel(jQuery('#ano'),       'Todos');
    initSel(jQuery('#candidato'), 'Todos os candidatos');
})();
</script>

</body>
</html>