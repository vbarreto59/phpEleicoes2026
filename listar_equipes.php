<?php
// ------------------------------------------------------------
// listar_equipes.php — Relatório de Equipes com Todos os Membros e Comparativo Urnas x Meta
// ------------------------------------------------------------
require_once __DIR__ . '/conn_eleicoes.php';
require_once __DIR__ . '/auth.php';
date_default_timezone_set('America/Sao_Paulo');

$pdo = new PDO(
    "mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4",
    $DB_USER, $DB_PASS,
    [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]
);

// ============================================================
// USUÁRIO LOGADO
// ============================================================
$__u = usuarioLogado();
$__perfil       = $__u['perfil'] ?? 'consulta';
$__rotuloPerfil = function_exists('rotuloPerfil') ? rotuloPerfil($__perfil) : strtoupper($__perfil);
$__classePerfil = function_exists('classePerfil') ? classePerfil($__perfil) : ('perfil-' . $__perfil);

// ============================================================
// DETECÇÃO DE TABELAS E COLUNAS
// ============================================================
$colunasVotos = [];
foreach ($pdo->query("SHOW COLUMNS FROM votos") as $c) $colunasVotos[] = $c['Field'];

$candidatosVotos = [
    'votos','quantidade','total','qtde','qtd','totalVotos','total_votos',
    'num_votos','votosValidos','numVotos','votos_validos','comparecimento',
    'votosCandidato','qtdVotos',
];
$COL_VOTOS = null;
foreach ($candidatosVotos as $cand) {
    if (in_array($cand, $colunasVotos, true)) { $COL_VOTOS = $cand; break; }
}
if ($COL_VOTOS === null) {
    foreach ($pdo->query("SHOW COLUMNS FROM votos") as $c) {
        $field = $c['Field'];
        $type  = strtolower($c['Type']);
        if (in_array($field, ['numeroZona','numeroSecao','id'], true)) continue;
        if (str_contains($type,'int')||str_contains($type,'decimal')
            ||str_contains($type,'float')||str_contains($type,'double')) {
            $COL_VOTOS = $field; break;
        }
    }
}
if ($COL_VOTOS === null) die("Coluna de votos não detectada.");

$temTipoVotavel   = in_array('cdTipoVotavel',  $colunasVotos, true);
$temCargoPergunta = in_array('cargoPergunta', $colunasVotos, true);

$temTabEquipes     = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_equipes'")->fetchColumn();
$temTabMembros     = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_membros'")->fetchColumn();
$temTabMembroSecao = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_membro_secao'")->fetchColumn();

$temColEquipe = false;
if ($temTabMembros && $temTabEquipes) {
    foreach ($pdo->query("SHOW COLUMNS FROM lideranca_membros") as $c) {
        if ($c['Field'] === 'equipe_id') { $temColEquipe = true; break; }
    }
}

$tabEquipeSecao = null;
foreach (['equipe_secao', 'lideranca_equipe_secao'] as $candTab) {
    if ($pdo->query("SHOW TABLES LIKE '$candTab'")->fetchColumn()) {
        $tabEquipeSecao = $candTab;
        break;
    }
}

$colunasCoord = [];
foreach ($pdo->query("SHOW COLUMNS FROM coordenadores") as $c) $colunasCoord[] = $c['Field'];
$temAnoCampanhaCoord     = in_array('ano_campanha',     $colunasCoord, true);
$temNumeroCandidatoCoord = in_array('numero_candidato', $colunasCoord, true);

// ============================================================
// FILTROS GET
// ============================================================
$filtroAno       = (int)($_GET['ano'] ?? 0);
$filtroCandidato = (int)($_GET['candidato'] ?? 0);
$filtroCoord     = (int)($_GET['coordenador'] ?? 0);
$filtroLider     = (int)($_GET['lider'] ?? 0);
$filtroStatus    = $_GET['status'] ?? 'todas'; // todas | ativas | inativas
$filtroBusca     = trim($_GET['busca'] ?? '');

// ============================================================
// LISTAS PARA OS SELECTS
// ============================================================
$listaAnos = [];
if ($temAnoCampanhaCoord) {
    $listaAnos = $pdo->query("
        SELECT DISTINCT ano_campanha FROM coordenadores WHERE ano_campanha > 0 ORDER BY ano_campanha DESC
    ")->fetchAll(PDO::FETCH_COLUMN);
}

$listaCandidatos = [];
if ($temNumeroCandidatoCoord) {
    $sqlCand = "
        SELECT DISTINCT c.numero_candidato AS numero,
               COALESCE((SELECT v.nomeCandidatoResp FROM votos v WHERE v.numero = c.numero_candidato AND v.nomeCandidatoResp <> '' LIMIT 1), CONCAT('Candidato ', c.numero_candidato)) AS nome
          FROM coordenadores c
         WHERE c.numero_candidato > 0
    ";
    $parsCand = [];
    if ($filtroAno > 0 && $temAnoCampanhaCoord) {
        $sqlCand .= " AND c.ano_campanha = :ano";
        $parsCand[':ano'] = $filtroAno;
    }
    $sqlCand .= " ORDER BY nome";
    $stmt = $pdo->prepare($sqlCand);
    $stmt->execute($parsCand);
    $listaCandidatos = $stmt->fetchAll();
}

$sqlCoord = "SELECT id, nome FROM coordenadores WHERE 1=1";
$parsCoord = [];
if ($filtroAno > 0 && $temAnoCampanhaCoord)           { $sqlCoord .= " AND ano_campanha = :ano";     $parsCoord[':ano'] = $filtroAno; }
if ($filtroCandidato > 0 && $temNumeroCandidatoCoord) { $sqlCoord .= " AND numero_candidato = :num"; $parsCoord[':num'] = $filtroCandidato; }
$sqlCoord .= " ORDER BY nome";
$stmt = $pdo->prepare($sqlCoord);
$stmt->execute($parsCoord);
$listaCoordenadores = $stmt->fetchAll();

$sqlLider = "SELECT l.id, l.nome FROM liderancas l INNER JOIN coordenadores c ON c.id = l.coordenador_id WHERE 1=1";
$parsLider = [];
if ($filtroAno > 0 && $temAnoCampanhaCoord)           { $sqlLider .= " AND c.ano_campanha = :ano";     $parsLider[':ano'] = $filtroAno; }
if ($filtroCandidato > 0 && $temNumeroCandidatoCoord) { $sqlLider .= " AND c.numero_candidato = :num"; $parsLider[':num'] = $filtroCandidato; }
if ($filtroCoord > 0)                                 { $sqlLider .= " AND l.coordenador_id = :cid";   $parsLider[':cid'] = $filtroCoord; }
$sqlLider .= " ORDER BY l.nome";
$stmt = $pdo->prepare($sqlLider);
$stmt->execute($parsLider);
$listaLiderancas = $stmt->fetchAll();

// ============================================================
// CONSULTA PRINCIPAL DAS EQUIPES
// ============================================================
$equipes          = [];
$membrosPorEquipe = [];
$kpi = [
    'total_equipes' => 0,
    'ativas'        => 0,
    'inativas'      => 0,
    'total_membros' => 0,
    'total_meta'    => 0,
    'total_votos'   => 0,
    'total_secoes'  => 0,
];

if ($temTabEquipes) {
    $where  = [];
    $params = [];

    if ($filtroAno > 0 && $temAnoCampanhaCoord)           { $where[] = "c.ano_campanha = :ano";     $params[':ano'] = $filtroAno; }
    if ($filtroCandidato > 0 && $temNumeroCandidatoCoord) { $where[] = "c.numero_candidato = :num"; $params[':num'] = $filtroCandidato; }
    if ($filtroCoord > 0)                                 { $where[] = "c.id = :cid";               $params[':cid'] = $filtroCoord; }
    if ($filtroLider > 0)                                 { $where[] = "l.id = :lid";               $params[':lid'] = $filtroLider; }
    if ($filtroStatus === 'ativas')                       { $where[] = "e.ativo = 1"; }
    if ($filtroStatus === 'inativas')                     { $where[] = "e.ativo = 0"; }
    if ($filtroBusca !== '') {
        $where[] = "(e.nome LIKE :busca OR e.descricao LIKE :busca OR l.nome LIKE :busca OR resp.nome LIKE :busca OR c.nome LIKE :busca)";
        $params[':busca'] = '%' . $filtroBusca . '%';
    }

    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    // Filtro de votos do candidato da coordenadoria
    $filtroCandVotos = "
        AND v.numero = c.numero_candidato
        AND v.ano = c.ano_campanha
        AND v.nomeCandidatoResp <> ''
    ";
    if ($temTipoVotavel)  $filtroCandVotos .= " AND v.cdTipoVotavel = 1 ";
    if ($temCargoPergunta) {
        $filtroCandVotos .= "
            AND v.cargoPergunta = (
                SELECT v2.cargoPergunta FROM votos v2
                 WHERE v2.numero = c.numero_candidato
                   AND v2.ano = c.ano_campanha
                   AND v2.nomeCandidatoResp <> ''
                 GROUP BY v2.cargoPergunta
                 ORDER BY SUM(v2.`$COL_VOTOS`) DESC
                 LIMIT 1
            )
        ";
    }

    $subMembros = ($temTabMembros && $temColEquipe) ? "
        (SELECT COUNT(*) FROM lideranca_membros m WHERE m.equipe_id = e.id AND m.ativo = 1) AS qtd_membros_ativos,
        (SELECT COUNT(*) FROM lideranca_membros m WHERE m.equipe_id = e.id) AS qtd_membros_total,
        (SELECT COALESCE(SUM(m.expectativa_votos), 0) FROM lideranca_membros m WHERE m.equipe_id = e.id AND m.ativo = 1) AS meta_equipe,
    " : "
        0 AS qtd_membros_ativos,
        0 AS qtd_membros_total,
        0 AS meta_equipe,
    ";

    // Seções e Votos das Urnas da equipe (prioriza tabela de seções da equipe; se não existir, soma pelas seções dos membros da equipe)
    if ($tabEquipeSecao !== null) {
        $subSecoes = "
            (SELECT COUNT(*) FROM `$tabEquipeSecao` es WHERE es.equipe_id = e.id) AS qtd_secoes,
            (SELECT GROUP_CONCAT(
                        CONCAT('#Z', es.numeroZona, '-S', es.numeroSecao)
                        ORDER BY es.numeroZona, es.numeroSecao
                        SEPARATOR ', '
                    )
               FROM `$tabEquipeSecao` es
              WHERE es.equipe_id = e.id) AS secoes_str,
            (SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
               FROM votos v
              WHERE 1=1 $filtroCandVotos
                AND EXISTS (
                    SELECT 1 FROM `$tabEquipeSecao` es
                     WHERE es.equipe_id = e.id
                       AND es.numeroZona = v.numeroZona
                       AND es.numeroSecao = v.numeroSecao
                )) AS votos_urnas_equipe,
        ";
    } elseif ($temTabMembroSecao && $temColEquipe) {
        $subSecoes = "
            (SELECT COUNT(DISTINCT CONCAT(lms.numeroZona, '_', lms.numeroSecao))
               FROM lideranca_membro_secao lms
               JOIN lideranca_membros m ON m.id = lms.membro_id
              WHERE m.equipe_id = e.id) AS qtd_secoes,
            (SELECT GROUP_CONCAT(
                        DISTINCT CONCAT('#Z', lms.numeroZona, '-S', lms.numeroSecao)
                        ORDER BY lms.numeroZona, lms.numeroSecao
                        SEPARATOR ', '
                    )
               FROM lideranca_membro_secao lms
               JOIN lideranca_membros m ON m.id = lms.membro_id
              WHERE m.equipe_id = e.id) AS secoes_str,
            (SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
               FROM votos v
              WHERE 1=1 $filtroCandVotos
                AND EXISTS (
                    SELECT 1 FROM lideranca_membro_secao lms
                    JOIN lideranca_membros m ON m.id = lms.membro_id
                     WHERE m.equipe_id = e.id
                       AND lms.numeroZona = v.numeroZona
                       AND lms.numeroSecao = v.numeroSecao
                )) AS votos_urnas_equipe,
        ";
    } else {
        $subSecoes = "
            0 AS qtd_secoes,
            '' AS secoes_str,
            0 AS votos_urnas_equipe,
        ";
    }

    $colAno  = $temAnoCampanhaCoord ? "c.ano_campanha," : "NULL AS ano_campanha,";
    $colCand = $temNumeroCandidatoCoord ? "c.numero_candidato," : "NULL AS numero_candidato,";

    $sql = "
        SELECT e.id, e.lider_id, e.nome, e.descricao, e.ativo, e.responsavel_membro_id,
               resp.nome AS responsavel_nome,
               resp.telefone AS responsavel_telefone,
               l.nome AS lider_nome,
               l.telefone AS lider_telefone,
               c.nome AS coordenador_nome,
               $colAno
               $colCand
               $subMembros
               $subSecoes
               1 AS _ok
          FROM lideranca_equipes e
          INNER JOIN liderancas l ON l.id = e.lider_id
          INNER JOIN coordenadores c ON c.id = l.coordenador_id
          LEFT JOIN lideranca_membros resp ON resp.id = e.responsavel_membro_id
          $whereSql
          ORDER BY c.nome ASC, l.nome ASC, e.nome ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $equipes = $stmt->fetchAll();

    foreach ($equipes as $eq) {
        $kpi['total_equipes']++;
        if ((int)$eq['ativo'] === 1) $kpi['ativas']++; else $kpi['inativas']++;
        $kpi['total_membros'] += (int)$eq['qtd_membros_ativos'];
        $kpi['total_meta']    += (int)$eq['meta_equipe'];
        $kpi['total_votos']   += (int)$eq['votos_urnas_equipe'];
        $kpi['total_secoes']  += (int)$eq['qtd_secoes'];
    }

    // Carrega todos os membros de cada equipe exibida
    if ($temTabMembros && $temColEquipe && !empty($equipes)) {
        $idsEq = array_map(fn($x) => (int)$x['id'], $equipes);
        $inEq  = implode(',', $idsEq);

        $sqlM = "
            SELECT m.id, m.equipe_id, m.nome, m.apelido, m.telefone, m.comunidade_bairro,
                   m.expectativa_votos, m.ativo
              FROM lideranca_membros m
             WHERE m.equipe_id IN ($inEq)
             ORDER BY m.ativo DESC, m.nome ASC
        ";
        foreach ($pdo->query($sqlM) as $mb) {
            $membrosPorEquipe[(int)$mb['equipe_id']][] = $mb;
        }
    }
}

$kpiDifTotal = $kpi['total_votos'] - $kpi['total_meta'];
$kpiPctTotal = $kpi['total_meta'] > 0 ? round(($kpi['total_votos'] / $kpi['total_meta']) * 100, 1) : null;
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Relatório de Equipes e Membros</title>
<style>
    * { box-sizing: border-box; }
    body {
        font-family: Arial, sans-serif;
        margin: 20px;
        background: #f5f7fa;
        color: #333;
    }
    .topo-nav {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 14px;
        flex-wrap: wrap;
        gap: 10px;
    }
    .topo-nav a {
        color: #0069d9;
        text-decoration: none;
        font-weight: bold;
        font-size: 14px;
        margin-right: 14px;
    }
    .topo-nav a:hover { text-decoration: underline; }

    .barra-usuario {
        background: #fff;
        padding: 10px 16px;
        border-radius: 6px;
        box-shadow: 0 1px 3px rgba(0,0,0,.08);
        display: flex;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
        font-size: 13.5px;
        margin-bottom: 18px;
        border-left: 5px solid #6f42c1;
    }
    .perfil-tag {
        font-size: 10px; padding: 2px 8px; border-radius: 8px;
        font-weight: bold; letter-spacing: .5px; background: #e6f0fa; color: #0069d9;
    }
    .perfil-tag.perfil-super { background: #dc3545; color: #fff; }
    .perfil-tag.perfil-admin { background: #fff3cd; color: #856404; }

    h1 { margin: 0 0 14px 0; font-size: 23px; color: #1f2d3d; }

    /* Filtros */
    .form-filtros {
        background: #fff;
        padding: 15px 18px;
        border-radius: 8px;
        box-shadow: 0 1px 4px rgba(0,0,0,.08);
        margin-bottom: 20px;
        display: flex;
        flex-wrap: wrap;
        align-items: flex-end;
        gap: 12px;
    }
    .filtro-item { display: flex; flex-direction: column; gap: 4px; }
    .filtro-item label { font-size: 12px; font-weight: bold; color: #555; }
    .filtro-item select, .filtro-item input[type="text"] {
        padding: 7px 10px;
        border: 1px solid #ccc;
        border-radius: 4px;
        font-size: 13.5px;
        background: #fff;
    }
    .btn {
        display: inline-block;
        padding: 8px 14px;
        border-radius: 4px;
        border: none;
        cursor: pointer;
        text-decoration: none;
        font-size: 13.5px;
        font-weight: bold;
        font-family: inherit;
    }
    .btn-primary { background: #0069d9; color: #fff; } .btn-primary:hover { background: #0053b3; }
    .btn-sec     { background: #6c757d; color: #fff; } .btn-sec:hover     { background: #5a6268; }
    .btn-print   { background: #17a2b8; color: #fff; } .btn-print:hover   { background: #138496; }

    /* KPIs */
    .kpis {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 14px;
        margin-bottom: 22px;
    }
    .kpi {
        background: #fff;
        border-radius: 8px;
        padding: 14px 18px;
        box-shadow: 0 1px 3px rgba(0,0,0,.09);
        border-left: 5px solid #6f42c1;
    }
    .kpi .rotulo { font-size: 11.5px; text-transform: uppercase; color: #666; letter-spacing: .7px; font-weight: bold; }
    .kpi .valor  { font-size: 25px; font-weight: bold; color: #6f42c1; margin-top: 4px; }
    .kpi .mini   { font-size: 11.5px; color: #666; margin-top: 4px; }
    .kpi.azul     { border-left-color: #0069d9; } .kpi.azul .valor     { color: #0069d9; }
    .kpi.laranja  { border-left-color: #fd7e14; } .kpi.laranja .valor  { color: #fd7e14; }
    .kpi.teal     { border-left-color: #17a2b8; } .kpi.teal .valor     { color: #17a2b8; }
    .kpi.verde    { border-left-color: #28a745; } .kpi.verde .valor    { color: #28a745; }
    .kpi.vermelho { border-left-color: #dc3545; } .kpi.vermelho .valor { color: #dc3545; }

    /* Bloco de relatório por Equipe */
    .card-equipe {
        background: #fff;
        border: 1px solid #d5c4fa;
        border-radius: 8px;
        box-shadow: 0 2px 5px rgba(0,0,0,.06);
        margin-bottom: 22px;
        overflow: hidden;
        page-break-inside: avoid;
    }
    .eq-cabecalho {
        background: #1f3a60;
        color: #fff;
        padding: 12px 16px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }
    .eq-titulo {
        font-size: 17px;
        font-weight: bold;
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }
    .eq-info-grid {
        background: #f4f1fc;
        padding: 12px 16px;
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
        gap: 10px 18px;
        border-bottom: 1px solid #e2d9f3;
        font-size: 13px;
    }
    .eq-info-item strong {
        display: block;
        font-size: 11px;
        text-transform: uppercase;
        color: #6c5ce7;
        margin-bottom: 2px;
        letter-spacing: .4px;
    }
    .eq-secoes {
        background: #faf7ff;
        padding: 8px 16px;
        font-size: 12px;
        color: #4c2889;
        border-bottom: 1px solid #e2d9f3;
        font-family: 'Courier New', monospace;
    }
    .eq-descricao {
        background: #fffdf5;
        padding: 8px 16px;
        font-size: 12.5px;
        color: #555;
        border-bottom: 1px solid #eee;
    }

    .prog-bar {
        background: #e9ecef;
        height: 7px;
        border-radius: 4px;
        overflow: hidden;
        margin-top: 5px;
        max-width: 160px;
    }
    .prog-fill      { height: 100%; background: #28a745; }
    .prog-fill.med  { background: #ffc107; }
    .prog-fill.ruim { background: #dc3545; }

    table { border-collapse: collapse; width: 100%; }
    th, td { border: 1px solid #dee2e6; padding: 7px 10px; font-size: 12.5px; vertical-align: middle; }
    th { background: #6f42c1; color: #fff; text-align: left; font-size: 12px; }
    tbody tr:nth-child(even) { background: #f9fbfd; }
    tbody tr:hover { background: #f3ecff; }
    tr.row-subtotal td {
        background: #f3ecff;
        font-weight: bold;
        border-top: 2px solid #6f42c1;
    }
    .num { text-align: right; }
    .centro { text-align: center; }

    .badge {
        display: inline-block; padding: 2px 8px; border-radius: 12px;
        font-size: 11px; font-weight: bold; white-space: nowrap;
    }
    .b-ativo    { background: #d4f5dd; color: #1c7a34; }
    .b-inativo  { background: #e9ecef; color: #555; }
    .b-meta     { background: #fff0e0; color: #c25b00; }
    .b-urnas    { background: #d9edf7; color: #0c5460; }
    .b-sec      { background: #fff8e1; color: #8a6d00; }
    .b-pos      { background: #d4f5dd; color: #1c7a34; }
    .b-neg      { background: #fdecea; color: #a71d2a; }
    .b-zero     { background: #f0f0f0; color: #666; }
    .b-pct-ok   { background: #d4f5dd; color: #1c7a34; }
    .b-pct-med  { background: #fff3cd; color: #856404; }
    .b-pct-ruim { background: #fdecea; color: #a71d2a; }
    .vazio      { color: #999; font-style: italic; font-size: 12px; }

    .aviso {
        background: #fff3cd; color: #856404; padding: 18px; border-radius: 8px;
        border-left: 5px solid #ffc107; font-size: 14px;
    }
    .cabecalho-impressao { display: none; }

    @media print {
        body { background: #fff; margin: 0; font-size: 11px; }
        .topo-nav, .barra-usuario, .form-filtros, .no-print { display: none !important; }
        .cabecalho-impressao {
            display: block;
            margin-bottom: 14px;
            border-bottom: 2px solid #1f3a60;
            padding-bottom: 8px;
        }
        .card-equipe { box-shadow: none; border: 1px solid #aaa; margin-bottom: 16px; }
        .eq-cabecalho { background: #1f3a60 !important; color: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .eq-info-grid { background: #f4f1fc !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        th { background: #6f42c1 !important; color: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
</style>
</head>
<body>

<div class="topo-nav">
    <div>
        <a href="index_card.php">&larr; Menu Principal</a>
        <a href="relatorio_liderancas.php">📊 Relatório de Lideranças</a>
        <a href="cadastrar_liderancas.php">📋 Cadastro de Lideranças</a>
    </div>
    <?php if ($equipes): ?>
        <button type="button" class="btn btn-print" onclick="window.print();">🖨️ Imprimir / Salvar PDF</button>
    <?php endif; ?>
</div>

<div class="barra-usuario">
    <span>👤 Olá, <strong><?= htmlspecialchars($__u['nome'] ?? '—') ?></strong></span>
    <span class="perfil-tag <?= htmlspecialchars($__classePerfil) ?>"><?= htmlspecialchars($__rotuloPerfil) ?></span>
</div>

<h1>🧩 Relatório de Equipes e Membros</h1>

<?php if (!$temTabEquipes): ?>
    <div class="aviso">⚠️ A tabela <strong>lideranca_equipes</strong> não foi encontrada no banco de dados.</div>
<?php else: ?>

<form method="get" action="listar_equipes.php" class="form-filtros">
    <?php if ($listaAnos): ?>
    <div class="filtro-item">
        <label for="ano">Ano</label>
        <select name="ano" id="ano" onchange="this.form.submit();">
            <option value="0">— Todos —</option>
            <?php foreach ($listaAnos as $a): ?>
                <option value="<?= (int)$a ?>" <?= ((int)$a === $filtroAno) ? 'selected' : '' ?>><?= (int)$a ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php endif; ?>

    <?php if ($listaCandidatos): ?>
    <div class="filtro-item">
        <label for="candidato">Candidato</label>
        <select name="candidato" id="candidato" style="min-width:200px;" onchange="this.form.submit();">
            <option value="0">— Todos —</option>
            <?php foreach ($listaCandidatos as $c): ?>
                <option value="<?= (int)$c['numero'] ?>" <?= ((int)$c['numero'] === $filtroCandidato) ? 'selected' : '' ?>>
                    Nº <?= (int)$c['numero'] ?> — <?= htmlspecialchars($c['nome']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php endif; ?>

    <div class="filtro-item">
        <label for="coordenador">Coordenador</label>
        <select name="coordenador" id="coordenador" onchange="this.form.lider.value='0'; this.form.submit();">
            <option value="0">— Todos —</option>
            <?php foreach ($listaCoordenadores as $co): ?>
                <option value="<?= (int)$co['id'] ?>" <?= ((int)$co['id'] === $filtroCoord) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($co['nome']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="filtro-item">
        <label for="lider">Liderança</label>
        <select name="lider" id="lider">
            <option value="0">— Todas —</option>
            <?php foreach ($listaLiderancas as $li): ?>
                <option value="<?= (int)$li['id'] ?>" <?= ((int)$li['id'] === $filtroLider) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($li['nome']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="filtro-item">
        <label for="status">Situação</label>
        <select name="status" id="status">
            <option value="todas"    <?= $filtroStatus === 'todas'    ? 'selected' : '' ?>>Todas</option>
            <option value="ativas"   <?= $filtroStatus === 'ativas'   ? 'selected' : '' ?>>Somente Ativas</option>
            <option value="inativas" <?= $filtroStatus === 'inativas' ? 'selected' : '' ?>>Somente Inativas</option>
        </select>
    </div>

    <div class="filtro-item">
        <label for="busca">Buscar (equipe, líder, coord. ou resp.)</label>
        <input type="text" name="busca" id="busca" value="<?= htmlspecialchars($filtroBusca) ?>" placeholder="Digite para filtrar..." style="min-width:220px;">
    </div>

    <div>
        <button type="submit" class="btn btn-primary">🔎 Filtrar</button>
        <a href="listar_equipes.php" class="btn btn-sec">Exibir Todas</a>
    </div>
</form>

<div class="cabecalho-impressao">
    <h2 style="margin:0;">Relatório de Equipes e Membros — Urnas × Metas</h2>
    <div>
        <strong>Emitido em:</strong> <?= date('d/m/Y H:i') ?>
        &nbsp;|&nbsp; <strong>Equipes:</strong> <?= count($equipes) ?>
        &nbsp;|&nbsp; <strong>Membros Ativos:</strong> <?= $kpi['total_membros'] ?>
        &nbsp;|&nbsp; <strong>Meta:</strong> <?= number_format($kpi['total_meta'], 0, ',', '.') ?>
        &nbsp;|&nbsp; <strong>Votos Urnas:</strong> <?= number_format($kpi['total_votos'], 0, ',', '.') ?>
    </div>
</div>

<!-- KPIs -->
<div class="kpis">
    <div class="kpi">
        <div class="rotulo">Total de Equipes</div>
        <div class="valor"><?= number_format($kpi['total_equipes'], 0, ',', '.') ?></div>
        <div class="mini"><strong><?= $kpi['ativas'] ?></strong> ativa(s) · <strong><?= $kpi['inativas'] ?></strong> inativa(s)</div>
    </div>
    <div class="kpi azul">
        <div class="rotulo">Membros Ativos</div>
        <div class="valor"><?= number_format($kpi['total_membros'], 0, ',', '.') ?></div>
        <div class="mini">Listados abaixo por equipe</div>
    </div>
    <div class="kpi teal">
        <div class="rotulo">Meta Total das Equipes</div>
        <div class="valor"><?= number_format($kpi['total_meta'], 0, ',', '.') ?></div>
        <div class="mini">Soma das metas dos membros ativos</div>
    </div>
    <div class="kpi <?= $kpiDifTotal >= 0 ? 'verde' : 'vermelho' ?>">
        <div class="rotulo">Votos nas Urnas × Saldo</div>
        <div class="valor"><?= number_format($kpi['total_votos'], 0, ',', '.') ?></div>
        <div class="mini">
            Saldo: <strong><?= ($kpiDifTotal > 0 ? '+' : '') . number_format($kpiDifTotal, 0, ',', '.') ?></strong>
            <?= $kpiPctTotal !== null ? ' (' . number_format($kpiPctTotal, 1, ',', '.') . '% da meta)' : '' ?>
        </div>
    </div>
    <?php if ($tabEquipeSecao !== null || $temTabMembroSecao): ?>
    <div class="kpi laranja">
        <div class="rotulo">Seções Vinculadas</div>
        <div class="valor"><?= number_format($kpi['total_secoes'], 0, ',', '.') ?></div>
        <div class="mini">Total atribuído às equipes</div>
    </div>
    <?php endif; ?>
</div>

<?php if (!$equipes): ?>
    <div class="aviso">Nenhuma equipe encontrada com os filtros selecionados.</div>
<?php else: ?>
    <?php $numEq = 1; foreach ($equipes as $eq):
        $eqId    = (int)$eq['id'];
        $membros = $membrosPorEquipe[$eqId] ?? [];
        $metaEq  = (int)$eq['meta_equipe'];
        $votosEq = (int)$eq['votos_urnas_equipe'];
        $difEq   = $votosEq - $metaEq;
        $pctEq   = $metaEq > 0 ? round(($votosEq / $metaEq) * 100, 1) : null;

        if ($pctEq === null)   { $pctEqCls = 'b-zero';     $fillEqCls = ''; }
        elseif ($pctEq >= 100) { $pctEqCls = 'b-pct-ok';   $fillEqCls = ''; }
        elseif ($pctEq >= 70)  { $pctEqCls = 'b-pct-med';  $fillEqCls = 'med'; }
        else                   { $pctEqCls = 'b-pct-ruim'; $fillEqCls = 'ruim'; }
        $difEqCls = $difEq > 0 ? 'b-pos' : ($difEq < 0 ? 'b-neg' : 'b-zero');
    ?>
    <div class="card-equipe">
        <!-- Cabeçalho com o nome da equipe -->
        <div class="eq-cabecalho">
            <div class="eq-titulo">
                <span>#<?= $numEq++ ?></span>
                <span>🧩 <?= htmlspecialchars($eq['nome']) ?></span>
                <?= (int)$eq['ativo'] === 1
                    ? '<span class="badge b-ativo">Ativa</span>'
                    : '<span class="badge b-inativo">Inativa</span>' ?>
            </div>
            <div class="no-print">
                <a href="gerenciar_equipes.php?lider_id=<?= (int)$eq['lider_id'] ?>" class="btn" style="background:#fff;color:#1f3a60;padding:5px 10px;font-size:12px;">
                    ⚙️ Gerenciar Equipe
                </a>
            </div>
        </div>

        <!-- Informações da equipe + Comparativo Meta x Urnas -->
        <div class="eq-info-grid">
            <div class="eq-info-item">
                <strong>Coordenador</strong>
                <?= htmlspecialchars($eq['coordenador_nome']) ?>
            </div>
            <div class="eq-info-item">
                <strong>Liderança</strong>
                <?= htmlspecialchars($eq['lider_nome']) ?>
                <?= !empty($eq['lider_telefone']) ? '<br><span style="font-size:11.5px;color:#666;">📞 ' . htmlspecialchars($eq['lider_telefone']) . '</span>' : '' ?>
            </div>
            <div class="eq-info-item">
                <strong>Responsável da Equipe</strong>
                <?php if (!empty($eq['responsavel_nome'])): ?>
                    ⭐ <?= htmlspecialchars($eq['responsavel_nome']) ?>
                    <?= !empty($eq['responsavel_telefone']) ? '<br><span style="font-size:11.5px;color:#666;">📞 ' . htmlspecialchars($eq['responsavel_telefone']) . '</span>' : '' ?>
                <?php else: ?>
                    <span class="vazio">Não definido</span>
                <?php endif; ?>
            </div>
            <div class="eq-info-item">
                <strong>Meta × Votos nas Urnas</strong>
                <span class="badge b-meta">Meta: <?= number_format($metaEq, 0, ',', '.') ?></span>
                <span class="badge b-urnas">Urnas: <?= number_format($votosEq, 0, ',', '.') ?></span>
                <span class="badge <?= $difEqCls ?>">Saldo: <?= ($difEq > 0 ? '+' : '') . number_format($difEq, 0, ',', '.') ?></span>
                <?php if ($pctEq !== null): ?>
                    <span class="badge <?= $pctEqCls ?>"><?= number_format($pctEq, 1, ',', '.') ?>%</span>
                    <div class="prog-bar">
                        <div class="prog-fill <?= $fillEqCls ?>" style="width:<?= min(100, $pctEq) ?>%;"></div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!empty($eq['descricao'])): ?>
            <div class="eq-descricao"><strong>Descrição:</strong> <?= htmlspecialchars($eq['descricao']) ?></div>
        <?php endif; ?>

        <?php if (!empty($eq['secoes_str'])): ?>
            <div class="eq-secoes"><strong>Seções Vinculadas (<?= (int)$eq['qtd_secoes'] ?>):</strong> <?= htmlspecialchars($eq['secoes_str']) ?></div>
        <?php endif; ?>

        <!-- Listagem completa de todos os membros da equipe -->
        <table>
            <thead>
                <tr>
                    <th style="width:40px;">#</th>
                    <th>Membro</th>
                    <th>Comunidade / Bairro</th>
                    <th style="width:130px;">Telefone</th>
                    <th class="num" style="width:95px;">Meta</th>
                    <th class="centro" style="width:85px;">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$membros): ?>
                    <tr><td colspan="6" class="vazio" style="text-align:center;padding:12px;">Nenhum membro cadastrado nesta equipe.</td></tr>
                <?php else: ?>
                    <?php $im = 1; $somaMetaAtivos = 0; foreach ($membros as $mb):
                        $ehResp = ((int)($eq['responsavel_membro_id'] ?? 0) === (int)$mb['id']);
                        $expMb  = (int)($mb['expectativa_votos'] ?? 0);
                        if ((int)$mb['ativo'] === 1) {
                            $somaMetaAtivos += $expMb;
                        }
                    ?>
                    <tr>
                        <td><?= $im++ ?></td>
                        <td>
                            <?= $ehResp ? '⭐ ' : '' ?><strong><?= htmlspecialchars($mb['nome']) ?></strong>
                            <?= !empty($mb['apelido']) ? ' (' . htmlspecialchars($mb['apelido']) . ')' : '' ?>
                        </td>
                        <td><?= !empty($mb['comunidade_bairro']) ? htmlspecialchars($mb['comunidade_bairro']) : '<span class="vazio">—</span>' ?></td>
                        <td><?= !empty($mb['telefone']) ? htmlspecialchars($mb['telefone']) : '<span class="vazio">—</span>' ?></td>
                        <td class="num"><?= $expMb > 0 ? number_format($expMb, 0, ',', '.') : '<span class="vazio">—</span>' ?></td>
                        <td class="centro">
                            <?= (int)$mb['ativo'] === 1 ? '<span class="badge b-ativo">Ativo</span>' : '<span class="badge b-inativo">Inativo</span>' ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="row-subtotal">
                        <td colspan="4" style="text-align:right;">Subtotal da Equipe (<?= count($membros) ?> membro(s)):</td>
                        <td class="num"><?= number_format($somaMetaAtivos, 0, ',', '.') ?></td>
                        <td class="centro"></td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php endif; ?>

</body>
</html>