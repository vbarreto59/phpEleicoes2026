<?php
// ------------------------------------------------------------
// relatorio_liderancas.php — Relatório de Desempenho das Lideranças (com ou sem grupo)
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
// DETECÇÃO DE COLUNAS E TABELAS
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

$colunasLider = [];
foreach ($pdo->query("SHOW COLUMNS FROM liderancas") as $c) $colunasLider[] = $c['Field'];
$temExpectativaLider = in_array('expectativa_votos', $colunasLider, true);

$colunasCoord = [];
foreach ($pdo->query("SHOW COLUMNS FROM coordenadores") as $c) $colunasCoord[] = $c['Field'];
$temNumeroCandidatoCoord = in_array('numero_candidato', $colunasCoord, true);
$temAnoCampanhaCoord     = in_array('ano_campanha',     $colunasCoord, true);

$temTabGrupo = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_membros'")->fetchColumn()
            && (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_membro_secao'")->fetchColumn();

// ============================================================
// FILTROS GET
// ============================================================
$filtroAno       = (int)($_GET['ano'] ?? 0);
$filtroCandidato = (int)($_GET['candidato'] ?? 0);
$filtroCoord     = (int)($_GET['coordenador'] ?? 0);
$filtroTipo      = $_GET['tipo'] ?? 'todos'; // todos | com_grupo | sem_grupo
$filtroStatus    = $_GET['status'] ?? 'ativas'; // todas | ativas | inativas
$ordenarPor      = $_GET['ordem'] ?? 'votos_desc'; // votos_desc | pct_desc | dif_desc | nome_asc

$mostrarRelatorio = ($filtroAno > 0 && $filtroCandidato > 0);

$listaAnos = $pdo->query("SELECT DISTINCT ano FROM votos WHERE ano > 0 ORDER BY ano DESC")->fetchAll(PDO::FETCH_COLUMN);

$listaCandidatos = [];
$infoCandidato   = null;
if ($filtroAno > 0) {
    $stmt = $pdo->prepare("
        SELECT numero, MIN(nomeCandidatoResp) AS nome, MIN(nomeCargoPerg) AS cargo
          FROM votos
         WHERE ano = :ano AND numero > 0 AND nomeCandidatoResp <> ''
         GROUP BY numero ORDER BY nome
    ");
    $stmt->execute([':ano' => $filtroAno]);
    $listaCandidatos = $stmt->fetchAll();

    foreach ($listaCandidatos as $c) {
        if ((int)$c['numero'] === $filtroCandidato) {
            $infoCandidato = $c;
            break;
        }
    }
}

$listaCoordenadores = [];
if ($mostrarRelatorio) {
    $sql = "SELECT c.id, c.nome FROM coordenadores c WHERE 1=1";
    $pars = [];
    if ($temAnoCampanhaCoord)     { $sql .= " AND c.ano_campanha = :ano";     $pars[':ano'] = $filtroAno; }
    if ($temNumeroCandidatoCoord) { $sql .= " AND c.numero_candidato = :num"; $pars[':num'] = $filtroCandidato; }
    $sql .= " ORDER BY c.nome";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($pars);
    $listaCoordenadores = $stmt->fetchAll();
}

// ============================================================
// CONSULTA PRINCIPAL DO RELATÓRIO
// ============================================================
$liderancas = [];
$membrosPorLider = [];

// KPIs Gerais
$kpi = [
    'total_liderancas'   => 0,
    'com_grupo'          => 0,
    'sem_grupo'          => 0,
    'total_membros'      => 0,
    'total_secoes'       => 0,
    'secoes_delegadas'   => 0,
    'meta_liderancas'    => 0,
    'meta_grupos'        => 0,
    'votos_urnas'        => 0,
    'votos_em_grupos'    => 0,
    'votos_individuais'  => 0,
];

if ($mostrarRelatorio) {
    $where  = [];
    $params = [];

    if ($temAnoCampanhaCoord)     { $where[] = "c.ano_campanha = :ano";     $params[':ano'] = $filtroAno; }
    if ($temNumeroCandidatoCoord) { $where[] = "c.numero_candidato = :num"; $params[':num'] = $filtroCandidato; }
    if ($filtroCoord > 0)         { $where[] = "c.id = :cid";               $params[':cid'] = $filtroCoord; }

    if ($filtroStatus === 'ativas')   $where[] = "l.ativo = 1";
    if ($filtroStatus === 'inativas') $where[] = "l.ativo = 0";

    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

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

    $expL = $temExpectativaLider ? "COALESCE(l.expectativa_votos, 0)" : "0";

    $subGrupo = $temTabGrupo ? "
        (SELECT COUNT(*) FROM lideranca_membros m WHERE m.lider_id = l.id AND m.ativo = 1) AS qtd_membros_ativos,
        (SELECT COUNT(*) FROM lideranca_membros m WHERE m.lider_id = l.id) AS qtd_membros_total,
        (SELECT COALESCE(SUM(m.expectativa_votos), 0) FROM lideranca_membros m WHERE m.lider_id = l.id AND m.ativo = 1) AS meta_grupo,
        (SELECT COUNT(DISTINCT CONCAT(lms.numeroZona, '_', lms.numeroSecao))
           FROM lideranca_membro_secao lms
           JOIN lideranca_membros m ON m.id = lms.membro_id AND m.ativo = 1
          WHERE lms.lider_id = l.id) AS secoes_delegadas_unicas,
        (SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
           FROM votos v
          WHERE 1=1 $filtroCandVotos
            AND EXISTS (
                SELECT 1 FROM lideranca_membro_secao lms
                JOIN lideranca_membros m ON m.id = lms.membro_id AND m.ativo = 1
                 WHERE lms.lider_id = l.id
                   AND lms.numeroZona = v.numeroZona
                   AND lms.numeroSecao = v.numeroSecao
            )) AS votos_urnas_grupo,
    " : "
        0 AS qtd_membros_ativos,
        0 AS qtd_membros_total,
        0 AS meta_grupo,
        0 AS secoes_delegadas_unicas,
        0 AS votos_urnas_grupo,
    ";

    $sql = "
        SELECT l.id, l.nome, l.telefone, l.ativo, l.coordenador_id,
               c.nome AS coordenador_nome,
               c.numero_candidato,
               c.ano_campanha,
               $expL AS meta_lider,
               $subGrupo
               (SELECT COUNT(*) FROM lider_secao ls WHERE ls.lider_id = l.id) AS total_secoes,
               (SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
                  FROM votos v
                 WHERE 1=1 $filtroCandVotos
                   AND EXISTS (
                       SELECT 1 FROM lider_secao ls
                        WHERE ls.lider_id = l.id
                          AND ls.numeroZona = v.numeroZona
                          AND ls.numeroSecao = v.numeroSecao
                   )) AS votos_urnas_total
          FROM liderancas l
          INNER JOIN coordenadores c ON c.id = l.coordenador_id
          $whereSql
          ORDER BY c.nome ASC, l.nome ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Filtra por tipo (com_grupo / sem_grupo) e calcula métricas
    foreach ($rows as $r) {
        $temGrupo = ((int)$r['qtd_membros_total'] > 0);
        if ($filtroTipo === 'com_grupo' && !$temGrupo) continue;
        if ($filtroTipo === 'sem_grupo' && $temGrupo)  continue;

        $metaLider = (int)$r['meta_lider'];
        $metaGrupo = (int)$r['meta_grupo'];
        // Meta de referência: usa a meta cadastrada na liderança; se estiver zerada mas o grupo tiver metas, usa a soma do grupo
        $metaRef   = $metaLider > 0 ? $metaLider : $metaGrupo;

        $votosTot  = (int)$r['votos_urnas_total'];
        $dif       = $votosTot - $metaRef;
        $pct       = $metaRef > 0 ? round(($votosTot / $metaRef) * 100, 1) : null;

        $r['tem_grupo'] = $temGrupo;
        $r['meta_ref']  = $metaRef;
        $r['diferenca'] = $dif;
        $r['pct']       = $pct;
        $r['votos_diretos_lider'] = max(0, $votosTot - (int)$r['votos_urnas_grupo']);
        $r['secoes_diretas_lider'] = max(0, (int)$r['total_secoes'] - (int)$r['secoes_delegadas_unicas']);

        $liderancas[] = $r;

        // Acumula KPIs
        $kpi['total_liderancas']++;
        if ($temGrupo) $kpi['com_grupo']++; else $kpi['sem_grupo']++;
        $kpi['total_membros']    += (int)$r['qtd_membros_ativos'];
        $kpi['total_secoes']     += (int)$r['total_secoes'];
        $kpi['secoes_delegadas'] += (int)$r['secoes_delegadas_unicas'];
        $kpi['meta_liderancas']  += $metaRef;
        $kpi['meta_grupos']      += $metaGrupo;
        $kpi['votos_urnas']      += $votosTot;
        if ($temGrupo) $kpi['votos_em_grupos'] += $votosTot;
        else           $kpi['votos_individuais'] += $votosTot;
    }

    // Ordenação escolhida
    usort($liderancas, function ($a, $b) use ($ordenarPor) {
        if ($ordenarPor === 'votos_desc') {
            return ($b['votos_urnas_total'] <=> $a['votos_urnas_total']) ?: strcmp($a['nome'], $b['nome']);
        }
        if ($ordenarPor === 'pct_desc') {
            $pa = $a['pct'] ?? -1;
            $pb = $b['pct'] ?? -1;
            return ($pb <=> $pa) ?: ($b['votos_urnas_total'] <=> $a['votos_urnas_total']);
        }
        if ($ordenarPor === 'dif_desc') {
            return ($b['diferenca'] <=> $a['diferenca']) ?: strcmp($a['nome'], $b['nome']);
        }
        return strcmp($a['nome'], $b['nome']);
    });

    // Busca detalhamento dos integrantes para as lideranças listadas
    if ($temTabGrupo && !empty($liderancas)) {
        $idsLider = array_map(fn($x) => (int)$x['id'], $liderancas);
        $inIds    = implode(',', $idsLider);

        $sqlMembros = "
            SELECT m.*,
                   (SELECT COUNT(*)
                      FROM lideranca_membro_secao lms
                     WHERE lms.membro_id = m.id) AS qtd_secoes,
                   (SELECT GROUP_CONCAT(
                               CONCAT('#Z', lms.numeroZona, '-S', lms.numeroSecao)
                               ORDER BY lms.numeroZona, lms.numeroSecao
                               SEPARATOR ', '
                           )
                      FROM lideranca_membro_secao lms
                     WHERE lms.membro_id = m.id) AS secoes_str,
                   (SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
                      FROM votos v
                      JOIN liderancas l2 ON l2.id = m.lider_id
                      JOIN coordenadores c ON c.id = l2.coordenador_id
                     WHERE 1=1 $filtroCandVotos
                       AND EXISTS (
                           SELECT 1 FROM lideranca_membro_secao lms
                            WHERE lms.membro_id = m.id
                              AND lms.numeroZona = v.numeroZona
                              AND lms.numeroSecao = v.numeroSecao
                       )) AS votos_urnas_membro
              FROM lideranca_membros m
             WHERE m.lider_id IN ($inIds)
             ORDER BY m.lider_id ASC, m.ativo DESC, votos_urnas_membro DESC, m.nome ASC
        ";
        foreach ($pdo->query($sqlMembros) as $mb) {
            $mExp = (int)$mb['expectativa_votos'];
            $mUrn = (int)$mb['votos_urnas_membro'];
            $mb['diferenca'] = $mUrn - $mExp;
            $mb['pct']       = $mExp > 0 ? round(($mUrn / $mExp) * 100, 1) : null;
            $membrosPorLider[(int)$mb['lider_id']][] = $mb;
        }
    }
}

$kpiDifTotal = $kpi['votos_urnas'] - $kpi['meta_liderancas'];
$kpiPctTotal = $kpi['meta_liderancas'] > 0 ? round(($kpi['votos_urnas'] / $kpi['meta_liderancas']) * 100, 1) : null;
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Relatório de Desempenho das Lideranças</title>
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
        border-left: 5px solid #0069d9;
    }
    .perfil-tag {
        font-size: 10px; padding: 2px 8px; border-radius: 8px;
        font-weight: bold; letter-spacing: .5px; background: #e6f0fa; color: #0069d9;
    }
    .perfil-tag.perfil-super { background: #dc3545; color: #fff; }
    .perfil-tag.perfil-admin { background: #fff3cd; color: #856404; }

    h1 {
        margin: 0 0 14px 0;
        font-size: 23px;
        color: #1f2d3d;
    }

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
    .filtro-item {
        display: flex;
        flex-direction: column;
        gap: 4px;
    }
    .filtro-item label {
        font-size: 12px;
        font-weight: bold;
        color: #555;
    }
    .filtro-item select {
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
    .btn-roxo    { background: #6f42c1; color: #fff; } .btn-roxo:hover    { background: #59359a; }
    .btn-print   { background: #17a2b8; color: #fff; } .btn-print:hover   { background: #138496; }

    /* KPIs */
    .kpis {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
        gap: 14px;
        margin-bottom: 20px;
    }
    .kpi {
        background: #fff;
        border-radius: 8px;
        padding: 14px 18px;
        box-shadow: 0 1px 3px rgba(0,0,0,.09);
        border-left: 5px solid #0069d9;
    }
    .kpi .rotulo { font-size: 11.5px; text-transform: uppercase; color: #666; letter-spacing: .7px; font-weight: bold; }
    .kpi .valor  { font-size: 25px; font-weight: bold; color: #0069d9; margin-top: 4px; }
    .kpi .mini   { font-size: 11.5px; color: #666; margin-top: 4px; line-height: 1.4; }
    .kpi.roxo     { border-left-color: #6f42c1; } .kpi.roxo .valor     { color: #6f42c1; }
    .kpi.laranja  { border-left-color: #fd7e14; } .kpi.laranja .valor  { color: #fd7e14; }
    .kpi.teal     { border-left-color: #17a2b8; } .kpi.teal .valor     { color: #17a2b8; }
    .kpi.verde    { border-left-color: #28a745; } .kpi.verde .valor    { color: #28a745; }
    .kpi.vermelho { border-left-color: #dc3545; } .kpi.vermelho .valor { color: #dc3545; }

    .barra-acoes-rel {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 12px;
        flex-wrap: wrap;
        gap: 10px;
    }

    /* Tabela Principal */
    .tabela-wrap {
        background: #fff;
        border-radius: 8px;
        box-shadow: 0 1px 4px rgba(0,0,0,.08);
        overflow-x: auto;
        padding: 12px;
    }
    table {
        border-collapse: collapse;
        width: 100%;
    }
    th, td {
        border: 1px solid #dee2e6;
        padding: 8px 10px;
        font-size: 13px;
        vertical-align: middle;
    }
    th {
        background: #1f3a60;
        color: #fff;
        text-align: left;
        font-size: 12.5px;
    }
    tr.row-lider:nth-child(even) { background: #f9fbfd; }
    tr.row-lider:hover { background: #eef6ff; }
    tr.row-total td {
        background: #eef6ff;
        font-weight: bold;
        border-top: 2px solid #0069d9;
    }
    .num { text-align: right; }
    .centro { text-align: center; }

    /* Badges */
    .badge {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 12px;
        font-size: 11px;
        font-weight: bold;
        white-space: nowrap;
    }
    .b-grupo      { background: #ede5ff; color: #59359a; border: 1px solid #d5c4fa; }
    .b-individual { background: #e9ecef; color: #495057; }
    .b-coord      { background: #e7f3ff; color: #0a3d62; }
    .b-sec        { background: #fff8e1; color: #8a6d00; }
    .b-meta       { background: #fff0e0; color: #c25b00; }
    .b-urnas      { background: #d9edf7; color: #0c5460; }
    .b-pos        { background: #d4f5dd; color: #1c7a34; }
    .b-neg        { background: #fdecea; color: #a71d2a; }
    .b-zero       { background: #f0f0f0; color: #666; }
    .b-pct-ok     { background: #d4f5dd; color: #1c7a34; }
    .b-pct-med    { background: #fff3cd; color: #856404; }
    .b-pct-ruim   { background: #fdecea; color: #a71d2a; }
    .vazio        { color: #999; font-style: italic; font-size: 12px; }

    .prog-bar {
        background: #e9ecef;
        height: 7px;
        border-radius: 4px;
        overflow: hidden;
        margin-top: 4px;
        min-width: 70px;
    }
    .prog-fill {
        height: 100%;
        background: #28a745;
    }
    .prog-fill.med  { background: #ffc107; }
    .prog-fill.ruim { background: #dc3545; }

    .btn-detalhe {
        background: #6f42c1;
        color: #fff;
        border: none;
        border-radius: 4px;
        padding: 4px 8px;
        font-size: 11.5px;
        font-weight: bold;
        cursor: pointer;
    }
    .btn-detalhe:hover { background: #59359a; }

    /* Sub-tabela de membros do grupo */
    tr.row-subgrupo {
        background: #f8f5ff !important;
    }
    .subgrupo-box {
        padding: 10px 14px;
        border-left: 4px solid #6f42c1;
        background: #fff;
        border-radius: 6px;
        margin: 4px 0;
    }
    .subgrupo-titulo {
        font-size: 12.5px;
        font-weight: bold;
        color: #59359a;
        margin-bottom: 8px;
        display: flex;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 8px;
    }
    table.subtable th {
        background: #6f42c1;
        color: #fff;
        font-size: 11.5px;
        padding: 6px 8px;
    }
    table.subtable td {
        font-size: 12px;
        padding: 6px 8px;
    }
    .tags-secoes {
        font-family: 'Courier New', monospace;
        font-size: 11px;
        color: #59359a;
    }

    .aviso-selecione {
        background: #fff3cd;
        color: #856404;
        padding: 20px;
        border-radius: 8px;
        text-align: center;
        border-left: 5px solid #ffc107;
        font-size: 14px;
    }

    .cabecalho-impressao { display: none; }

    @media print {
        body { background: #fff; margin: 0; font-size: 11px; }
        .topo-nav, .barra-usuario, .form-filtros, .barra-acoes-rel, .no-print { display: none !important; }
        .cabecalho-impressao {
            display: block;
            margin-bottom: 14px;
            border-bottom: 2px solid #1f3a60;
            padding-bottom: 8px;
        }
        .tabela-wrap { box-shadow: none; padding: 0; }
        tr.row-subgrupo { display: table-row !important; }
        th { background: #1f3a60 !important; color: #fff !important; -webkit-print-color-adjust: exact; }
        table.subtable th { background: #6f42c1 !important; color: #fff !important; -webkit-print-color-adjust: exact; }
    }
</style>
</head>
<body>

<div class="topo-nav">
    <div>
        <a href="index_card.php">&larr; Menu Principal</a>
        <a href="cadastrar_liderancas.php?ano=<?= $filtroAno ?>&candidato=<?= $filtroCandidato ?>&coordenador=<?= $filtroCoord ?>">📋 Cadastro de Lideranças</a>
    </div>
    <?php if ($mostrarRelatorio && $liderancas): ?>
        <button type="button" class="btn btn-print" onclick="window.print();">🖨️ Imprimir / Salvar PDF</button>
    <?php endif; ?>
</div>

<div class="barra-usuario">
    <span>👤 Olá, <strong><?= htmlspecialchars($__u['nome'] ?? '—') ?></strong></span>
    <span class="perfil-tag <?= htmlspecialchars($__classePerfil) ?>"><?= htmlspecialchars($__rotuloPerfil) ?></span>
</div>

<h1>📊 Relatório de Desempenho das Lideranças</h1>

<form method="get" action="relatorio_liderancas.php" class="form-filtros" id="form-relatorio">
    <div class="filtro-item">
        <label for="ano">Ano da Campanha *</label>
        <select name="ano" id="ano" onchange="this.form.candidato.value='0'; if(this.form.coordenador) this.form.coordenador.value='0'; this.form.submit();">
            <option value="0">— Selecione —</option>
            <?php foreach ($listaAnos as $a): ?>
                <option value="<?= (int)$a ?>" <?= ((int)$a === $filtroAno) ? 'selected' : '' ?>><?= (int)$a ?></option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="filtro-item">
        <label for="candidato">Candidato *</label>
        <select name="candidato" id="candidato" style="min-width:260px;" onchange="if(this.form.coordenador) this.form.coordenador.value='0'; this.form.submit();">
            <option value="0">— Selecione —</option>
            <?php foreach ($listaCandidatos as $c): ?>
                <option value="<?= (int)$c['numero'] ?>" <?= ((int)$c['numero'] === $filtroCandidato) ? 'selected' : '' ?>>
                    Nº <?= (int)$c['numero'] ?> — <?= htmlspecialchars($c['nome']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <?php if ($mostrarRelatorio): ?>
    <div class="filtro-item">
        <label for="coordenador">Coordenador</label>
        <select name="coordenador" id="coordenador">
            <option value="0">— Todos —</option>
            <?php foreach ($listaCoordenadores as $co): ?>
                <option value="<?= (int)$co['id'] ?>" <?= ((int)$co['id'] === $filtroCoord) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($co['nome']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="filtro-item">
        <label for="tipo">Estrutura</label>
        <select name="tipo" id="tipo">
            <option value="todos"     <?= $filtroTipo === 'todos'     ? 'selected' : '' ?>>Todas (com ou sem grupo)</option>
            <option value="com_grupo" <?= $filtroTipo === 'com_grupo' ? 'selected' : '' ?>>Somente COM Grupo</option>
            <option value="sem_grupo" <?= $filtroTipo === 'sem_grupo' ? 'selected' : '' ?>>Somente SEM Grupo (Individual)</option>
        </select>
    </div>

    <div class="filtro-item">
        <label for="status">Situação</label>
        <select name="status" id="status">
            <option value="ativas"   <?= $filtroStatus === 'ativas'   ? 'selected' : '' ?>>Somente Ativas</option>
            <option value="todas"    <?= $filtroStatus === 'todas'    ? 'selected' : '' ?>>Todas</option>
            <option value="inativas" <?= $filtroStatus === 'inativas' ? 'selected' : '' ?>>Somente Inativas</option>
        </select>
    </div>

    <div class="filtro-item">
        <label for="ordem">Ordenar por</label>
        <select name="ordem" id="ordem">
            <option value="votos_desc" <?= $ordenarPor === 'votos_desc' ? 'selected' : '' ?>>Maior Votação</option>
            <option value="pct_desc"   <?= $ordenarPor === 'pct_desc'   ? 'selected' : '' ?>>Maior % Atingimento</option>
            <option value="dif_desc"   <?= $ordenarPor === 'dif_desc'   ? 'selected' : '' ?>>Maior Saldo (Votos - Meta)</option>
            <option value="nome_asc"   <?= $ordenarPor === 'nome_asc'   ? 'selected' : '' ?>>Ordem Alfabética</option>
        </select>
    </div>
    <?php endif; ?>

    <div>
        <button type="submit" class="btn btn-primary">🔎 Gerar Relatório</button>
        <a href="relatorio_liderancas.php" class="btn btn-sec">Limpar</a>
    </div>
</form>

<?php if (!$mostrarRelatorio): ?>

    <div class="aviso-selecione">
        ⚠️ Selecione o <strong>Ano da Campanha</strong> e o <strong>Candidato</strong> para emitir o relatório de desempenho das lideranças.
    </div>

<?php else: ?>

    <div class="cabecalho-impressao">
        <h2 style="margin:0;">Relatório de Desempenho das Lideranças — Eleições <?= (int)$filtroAno ?></h2>
        <div>
            <strong>Candidato:</strong> Nº <?= (int)$filtroCandidato ?> — <?= htmlspecialchars($infoCandidato['nome'] ?? '') ?>
            &nbsp;|&nbsp;
            <strong>Emitido em:</strong> <?= date('d/m/Y H:i') ?>
        </div>
    </div>

    <!-- KPIs -->
    <div class="kpis">
        <div class="kpi">
            <div class="rotulo">Lideranças Avaliadas</div>
            <div class="valor"><?= number_format($kpi['total_liderancas'], 0, ',', '.') ?></div>
            <div class="mini">
                <strong><?= $kpi['com_grupo'] ?></strong> com grupo · <strong><?= $kpi['sem_grupo'] ?></strong> individuais
            </div>
        </div>

        <div class="kpi roxo">
            <div class="rotulo">Integrantes nos Grupos</div>
            <div class="valor"><?= number_format($kpi['total_membros'], 0, ',', '.') ?></div>
            <div class="mini">Membros ativos vinculados</div>
        </div>

        <div class="kpi laranja">
            <div class="rotulo">Seções Cobertas</div>
            <div class="valor"><?= number_format($kpi['total_secoes'], 0, ',', '.') ?></div>
            <div class="mini">
                <?= number_format($kpi['secoes_delegadas'], 0, ',', '.') ?> delegadas a grupos ·
                <?= number_format(max(0, $kpi['total_secoes'] - $kpi['secoes_delegadas']), 0, ',', '.') ?> diretas
            </div>
        </div>

        <div class="kpi teal">
            <div class="rotulo">Expectativa Total</div>
            <div class="valor"><?= number_format($kpi['meta_liderancas'], 0, ',', '.') ?></div>
            <div class="mini">
                Soma metas dos grupos: <?= number_format($kpi['meta_grupos'], 0, ',', '.') ?>
            </div>
        </div>

        <div class="kpi <?= $kpiDifTotal >= 0 ? 'verde' : 'vermelho' ?>">
            <div class="rotulo">Votos nas Urnas × Saldo</div>
            <div class="valor"><?= number_format($kpi['votos_urnas'], 0, ',', '.') ?></div>
            <div class="mini">
                Saldo: <strong><?= ($kpiDifTotal > 0 ? '+' : '') . number_format($kpiDifTotal, 0, ',', '.') ?></strong>
                <?= $kpiPctTotal !== null ? ' (' . number_format($kpiPctTotal, 1, ',', '.') . '% da meta)' : '' ?>
            </div>
        </div>
    </div>

    <?php if ($kpi['com_grupo'] > 0): ?>
    <div class="barra-acoes-rel no-print">
        <div style="font-size:13px;color:#555;">
            💡 Clique em <strong>+ Grupo</strong> na linha da liderança para abrir o desempenho individual de cada membro.
        </div>
        <div>
            <button type="button" class="btn btn-roxo" id="btn-toggle-todos" style="font-size:12.5px;padding:6px 12px;">
                👥 Expandir todos os grupos
            </button>
        </div>
    </div>
    <?php endif; ?>

    <div class="tabela-wrap">
        <table>
            <thead>
                <tr>
                    <th style="width:38px;">#</th>
                    <th>Liderança</th>
                    <th>Coordenador</th>
                    <th style="width:130px;">Estrutura</th>
                    <th class="centro" style="width:120px;">Seções<br><span style="font-weight:normal;font-size:10.5px;">(Total / Delegadas)</span></th>
                    <th class="num" style="width:105px;">Meta Liderança</th>
                    <th class="num" style="width:105px;">Meta Grupo</th>
                    <th class="num" style="width:105px;">Votos Urnas</th>
                    <th class="num" style="width:95px;">Saldo</th>
                    <th style="width:115px;">Atingimento</th>
                    <th class="no-print" style="width:125px;">Detalhar</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$liderancas): ?>
                    <tr><td colspan="11" style="text-align:center;color:#999;padding:22px;">Nenhuma liderança encontrada para os filtros selecionados.</td></tr>
                <?php else: ?>
                    <?php $pos = 1; foreach ($liderancas as $l): ?>
                        <?php
                        $lid        = (int)$l['id'];
                        $temGrupo   = $l['tem_grupo'];
                        $qtdMembros = (int)$l['qtd_membros_ativos'];
                        $totSec     = (int)$l['total_secoes'];
                        $delSec     = (int)$l['secoes_delegadas_unicas'];
                        $metaLider  = (int)$l['meta_lider'];
                        $metaGrupo  = (int)$l['meta_grupo'];
                        $votosTot   = (int)$l['votos_urnas_total'];
                        $dif        = (int)$l['diferenca'];
                        $pct        = $l['pct'];

                        if ($pct === null)   { $pctCls = 'b-zero';     $fillCls = ''; }
                        elseif ($pct >= 100) { $pctCls = 'b-pct-ok';   $fillCls = ''; }
                        elseif ($pct >= 70)  { $pctCls = 'b-pct-med';  $fillCls = 'med'; }
                        else                 { $pctCls = 'b-pct-ruim'; $fillCls = 'ruim'; }

                        $difCls = $dif > 0 ? 'b-pos' : ($dif < 0 ? 'b-neg' : 'b-zero');
                        $listaMembros = $membrosPorLider[$lid] ?? [];
                        ?>
                        <tr class="row-lider">
                            <td><strong><?= $pos++ ?></strong></td>
                            <td>
                                <strong><?= htmlspecialchars($l['nome']) ?></strong>
                                <?php if ((int)$l['ativo'] === 0): ?>
                                    <span class="badge b-zero">Inativa</span>
                                <?php endif; ?>
                                <?php if (!empty($l['telefone'])): ?>
                                    <div style="font-size:11px;color:#666;">📞 <?= htmlspecialchars($l['telefone']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge b-coord"><?= htmlspecialchars($l['coordenador_nome']) ?></span></td>
                            <td>
                                <?php if ($temGrupo): ?>
                                    <span class="badge b-grupo">👥 Grupo (<?= $qtdMembros ?>)</span>
                                <?php else: ?>
                                    <span class="badge b-individual">👤 Individual</span>
                                <?php endif; ?>
                            </td>
                            <td class="centro">
                                <span class="badge b-sec"><?= $totSec ?></span>
                                <?php if ($temGrupo): ?>
                                    <div style="font-size:11px;color:#59359a;margin-top:2px;">
                                        <?= $delSec ?> delegadas
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="num">
                                <?= $metaLider > 0 ? '<span class="badge b-meta">' . number_format($metaLider, 0, ',', '.') . '</span>' : '<span class="vazio">—</span>' ?>
                            </td>
                            <td class="num">
                                <?php if ($temGrupo): ?>
                                    <?= $metaGrupo > 0 ? number_format($metaGrupo, 0, ',', '.') : '<span class="vazio">0</span>' ?>
                                <?php else: ?>
                                    <span class="vazio">N/A</span>
                                <?php endif; ?>
                            </td>
                            <td class="num">
                                <span class="badge b-urnas"><?= number_format($votosTot, 0, ',', '.') ?></span>
                            </td>
                            <td class="num">
                                <?php if ($l['meta_ref'] > 0 || $votosTot > 0): ?>
                                    <span class="badge <?= $difCls ?>"><?= ($dif > 0 ? '+' : '') . number_format($dif, 0, ',', '.') ?></span>
                                <?php else: ?>
                                    <span class="vazio">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($pct !== null): ?>
                                    <span class="badge <?= $pctCls ?>"><?= number_format($pct, 1, ',', '.') ?>%</span>
                                    <div class="prog-bar">
                                        <div class="prog-fill <?= $fillCls ?>" style="width:<?= min(100, $pct) ?>%;"></div>
                                    </div>
                                <?php else: ?>
                                    <span class="vazio">Sem meta</span>
                                <?php endif; ?>
                            </td>
                            <td class="no-print">
                                <?php if ($temGrupo): ?>
                                    <button type="button" class="btn-detalhe" data-target="sub-<?= $lid ?>">+ Grupo (<?= count($listaMembros) ?>)</button>
                                    <a href="lideranca_grupo.php?lider_id=<?= $lid ?>" target="_blank" title="Abrir gestão do grupo" style="font-size:12px;margin-left:4px;text-decoration:none;">⚙️</a>
                                <?php else: ?>
                                    <a href="lideranca_grupo.php?lider_id=<?= $lid ?>" target="_blank" style="font-size:11.5px;color:#6f42c1;text-decoration:none;">+ Criar grupo</a>
                                <?php endif; ?>
                            </td>
                        </tr>

                        <?php if ($temGrupo && $listaMembros): ?>
                        <tr class="row-subgrupo" id="sub-<?= $lid ?>" style="display:none;">
                            <td colspan="11">
                                <div class="subgrupo-box">
                                    <div class="subgrupo-titulo">
                                        <span>👥 Integrantes do Grupo de <?= htmlspecialchars($l['nome']) ?></span>
                                        <span style="font-weight:normal;color:#555;">
                                            Votos em seções delegadas: <strong><?= number_format((int)$l['votos_urnas_grupo'], 0, ',', '.') ?></strong>
                                            &nbsp;|&nbsp;
                                            Votos em seções não delegadas (diretas da liderança): <strong><?= number_format((int)$l['votos_diretos_lider'], 0, ',', '.') ?></strong>
                                        </span>
                                    </div>

                                    <table class="subtable">
                                        <thead>
                                            <tr>
                                                <th style="width:35px;">#</th>
                                                <th>Integrante</th>
                                                <th>Comunidade / Bairro</th>
                                                <th class="centro" style="width:70px;">Seções</th>
                                                <th>Seções Delegadas</th>
                                                <th class="num" style="width:90px;">Meta</th>
                                                <th class="num" style="width:95px;">Votos Urnas</th>
                                                <th class="num" style="width:90px;">Saldo</th>
                                                <th class="centro" style="width:85px;">% Meta</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php $idxM = 1; foreach ($listaMembros as $mb): ?>
                                                <?php
                                                $mExp = (int)$mb['expectativa_votos'];
                                                $mUrn = (int)$mb['votos_urnas_membro'];
                                                $mDif = (int)$mb['diferenca'];
                                                $mPct = $mb['pct'];
                                                $mDifCls = $mDif > 0 ? 'b-pos' : ($mDif < 0 ? 'b-neg' : 'b-zero');
                                                if ($mPct === null)   $mPctCls = 'b-zero';
                                                elseif ($mPct >= 100) $mPctCls = 'b-pct-ok';
                                                elseif ($mPct >= 70)  $mPctCls = 'b-pct-med';
                                                else                  $mPctCls = 'b-pct-ruim';
                                                ?>
                                                <tr>
                                                    <td><?= $idxM++ ?></td>
                                                    <td>
                                                        <strong><?= htmlspecialchars($mb['nome']) ?></strong>
                                                        <?= !empty($mb['apelido']) ? ' (' . htmlspecialchars($mb['apelido']) . ')' : '' ?>
                                                        <?= (int)$mb['ativo'] === 0 ? '<span class="badge b-zero">Inativo</span>' : '' ?>
                                                    </td>
                                                    <td><?= !empty($mb['comunidade_bairro']) ? htmlspecialchars($mb['comunidade_bairro']) : '<span class="vazio">—</span>' ?></td>
                                                    <td class="centro"><span class="badge b-sec"><?= (int)$mb['qtd_secoes'] ?></span></td>
                                                    <td class="tags-secoes">
                                                        <?= !empty($mb['secoes_str']) ? htmlspecialchars($mb['secoes_str']) : '<span class="vazio">Nenhuma seção delegada</span>' ?>
                                                    </td>
                                                    <td class="num"><?= $mExp > 0 ? number_format($mExp, 0, ',', '.') : '<span class="vazio">—</span>' ?></td>
                                                    <td class="num"><strong><?= number_format($mUrn, 0, ',', '.') ?></strong></td>
                                                    <td class="num">
                                                        <?php if ($mExp > 0 || $mUrn > 0): ?>
                                                            <span class="badge <?= $mDifCls ?>"><?= ($mDif > 0 ? '+' : '') . number_format($mDif, 0, ',', '.') ?></span>
                                                        <?php else: ?>
                                                            <span class="vazio">—</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="centro">
                                                        <?= $mPct !== null ? '<span class="badge ' . $mPctCls . '">' . number_format($mPct, 1, ',', '.') . '%</span>' : '<span class="vazio">—</span>' ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </td>
                        </tr>
                        <?php endif; ?>

                    <?php endforeach; ?>

                    <tr class="row-total">
                        <td colspan="4" style="text-align:right;">TOTAL CONSOLIDADO:</td>
                        <td class="centro"><?= number_format($kpi['total_secoes'], 0, ',', '.') ?></td>
                        <td class="num"><?= number_format($kpi['meta_liderancas'], 0, ',', '.') ?></td>
                        <td class="num"><?= number_format($kpi['meta_grupos'], 0, ',', '.') ?></td>
                        <td class="num"><?= number_format($kpi['votos_urnas'], 0, ',', '.') ?></td>
                        <td class="num"><?= ($kpiDifTotal > 0 ? '+' : '') . number_format($kpiDifTotal, 0, ',', '.') ?></td>
                        <td><?= $kpiPctTotal !== null ? number_format($kpiPctTotal, 1, ',', '.') . '%' : '—' ?></td>
                        <td class="no-print"></td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

<?php endif; ?>

<script>
(function () {
    // Expandir / recolher grupo individual
    document.querySelectorAll('.btn-detalhe').forEach(btn => {
        btn.addEventListener('click', function () {
            const targetId = this.getAttribute('data-target');
            const row = document.getElementById(targetId);
            if (!row) return;
            const aberto = row.style.display !== 'none';
            row.style.display = aberto ? 'none' : 'table-row';
            this.textContent = this.textContent.replace(aberto ? '− ' : '+ ', aberto ? '+ ' : '− ');
        });
    });

    // Expandir / recolher todos os grupos
    const btnTodos = document.getElementById('btn-toggle-todos');
    if (btnTodos) {
        let expandido = false;
        btnTodos.addEventListener('click', function () {
            expandido = !expandido;
            document.querySelectorAll('.row-subgrupo').forEach(r => {
                r.style.display = expandido ? 'table-row' : 'none';
            });
            document.querySelectorAll('.btn-detalhe').forEach(b => {
                b.textContent = b.textContent.replace(expandido ? '+ ' : '− ', expandido ? '− ' : '+ ');
            });
            this.textContent = expandido ? '👥 Recolher todos os grupos' : '👥 Expandir todos os grupos';
        });
    }
})();
</script>

</body>
</html>