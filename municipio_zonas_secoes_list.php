<?php
// ------------------------------------------------------------
// municipios_zonas_secoes.php
// Lista total de votos por município, por zonas e por seções.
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

// ============================================================
// FUNÇÕES AUXILIARES
// ============================================================
function esc($valor): string
{
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function fmtZona3($numero): string
{
    return str_pad((string)(int)$numero, 3, '0', STR_PAD_LEFT);
}

function fmtSecao4($numero): string
{
    return str_pad((string)(int)$numero, 4, '0', STR_PAD_LEFT);
}

// ============================================================
// USUÁRIO LOGADO
// ============================================================
$usuario = usuarioLogado();

$loginLower = mb_strtolower(trim((string)($usuario['login'] ?? '')), 'UTF-8');
$nomeLower  = mb_strtolower(trim((string)($usuario['nome'] ?? '')), 'UTF-8');
$perfil     = (string)($usuario['perfil'] ?? 'consulta');

$loginsDono = ['barreto', 'vbarreto'];
$nomesDono  = ['barreto', 'valter barreto'];

$ehDono = in_array($loginLower, $loginsDono, true)
       || in_array($nomeLower, $nomesDono, true);

$ehSuper      = ($perfil === 'superadmin');
$ehAdminNivel = ($perfil === 'admin');
$ehAdmin      = ($ehSuper || $ehAdminNivel);
$isAdmin      = ($ehAdmin && $ehDono);

$rotuloPerfil = function_exists('rotuloPerfil')
    ? rotuloPerfil($perfil)
    : strtoupper($perfil);

$classePerfil = function_exists('classePerfil')
    ? classePerfil($perfil)
    : 'perfil-' . $perfil;

// ============================================================
// FILTROS
// ============================================================
$ano       = trim((string)($_GET['ano'] ?? ''));
$municipio = trim((string)($_GET['municipio'] ?? ''));
$candidato = trim((string)($_GET['candidato'] ?? ''));
$minVotos  = trim((string)($_GET['min_votos'] ?? ''));
$minSecoes = trim((string)($_GET['min_secoes'] ?? ''));
$ordem     = trim((string)($_GET['ordem'] ?? 'municipio'));

if ($ano !== '' && (!ctype_digit($ano) || (int)$ano <= 0)) {
    $ano = '';
}

if ($minVotos !== '' && (!ctype_digit($minVotos) || (int)$minVotos < 0)) {
    $minVotos = '';
}

if ($minSecoes !== '' && (!ctype_digit($minSecoes) || (int)$minSecoes < 0)) {
    $minSecoes = '';
}

$ordensValidas = ['municipio', 'zona', 'votos', 'secoes'];
if (!in_array($ordem, $ordensValidas, true)) {
    $ordem = 'municipio';
}

// ============================================================
// VALIDAÇÃO: EXIGE PELO MENOS 2 FILTROS SELECIONADOS
// ============================================================
$qtdFiltrosAtivos = 0;
if ($ano !== '') {
    $qtdFiltrosAtivos++;
}
if ($municipio !== '') {
    $qtdFiltrosAtivos++;
}
if ($candidato !== '') {
    $qtdFiltrosAtivos++;
}
if ($minVotos !== '' && (int)$minVotos > 0) {
    $qtdFiltrosAtivos++;
}
if ($minSecoes !== '' && (int)$minSecoes > 0) {
    $qtdFiltrosAtivos++;
}

$filtrosSuficientes = ($qtdFiltrosAtivos >= 2);

// Estruturas de saída inicializadas vazias
$linhas              = []; // Totais por zona (compatível com o código anterior)
$totaisPorMunicipio  = []; // Total de votos do(s) município(s) selecionado(s)
$totaisPorZona       = []; // Totais detalhados por zona
$totaisPorSecao      = []; // Totais detalhados por seção
$hierarquia          = []; // Estrutura em árvore: Município -> Zonas -> Seções

$qtdMunicipios  = 0;
$totalZonas     = 0;
$totalSecoes    = 0;
$totalVotos     = 0;
$totalRegistros = 0;

// ============================================================
// CONSULTA PRINCIPAL (EXECUTA APENAS SE HOUVER >= 2 FILTROS)
// ============================================================
if ($filtrosSuficientes) {
    $filtros = [];
    $params  = [];

    if ($ano !== '') {
        $filtros[] = 'v.ano = :ano';
        $params[':ano'] = (int)$ano;
    }

    if ($municipio !== '') {
        $filtros[] = 'v.nomeMunicipio = :municipio';
        $params[':municipio'] = $municipio;
    }

    if ($candidato !== '') {
        $filtros[] = 'v.nomeCandidatoResp = :candidato';
        $params[':candidato'] = $candidato;
    }

    $whereSql = $filtros ? 'WHERE ' . implode(' AND ', $filtros) : '';


    // Busca agrupada até o nível de seção com dados de endereço
    $sql = "
        SELECT
            v.nomeMunicipio AS municipio,
            v.numeroZona,
            v.numeroSecao,
            MAX(se.nomeLocal) AS nomeLocal,
            MAX(se.endereco)  AS endereco,
            MAX(se.bairro)    AS bairro,
            SUM(v.qtdVotos)   AS votos_secao
        FROM votos v
        LEFT JOIN secoes_enderecos se
               ON se.numeroZona  = v.numeroZona
              AND se.numeroSecao = v.numeroSecao
        $whereSql
        GROUP BY v.nomeMunicipio, v.numeroZona, v.numeroSecao
        ORDER BY
            v.nomeMunicipio ASC,
            CAST(v.numeroZona AS UNSIGNED) ASC,
            CAST(v.numeroSecao AS UNSIGNED) ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $registrosBrutos = $stmt->fetchAll();

    // Agrupa por Município -> Zona -> Seções
    $zonasAgrupadas = [];

    foreach ($registrosBrutos as $reg) {
        $mun       = trim((string)$reg['municipio']);
        $zona      = (string)$reg['numeroZona'];
        $secao     = (string)$reg['numeroSecao'];
        $nomeLocal = trim((string)($reg['nomeLocal'] ?? ''));
        $endereco  = trim((string)($reg['endereco'] ?? ''));
        $bairro    = trim((string)($reg['bairro'] ?? ''));
        $votos     = (int)$reg['votos_secao'];

        $chaveZona = $mun . '||' . $zona;

        if (!isset($zonasAgrupadas[$chaveZona])) {
            $zonasAgrupadas[$chaveZona] = [
                'municipio'      => $mun,
                'numeroZona'     => $zona,
                'qtd_secoes'     => 0,
                'total_votos'    => 0,
                'secoes_detalhe' => [],
            ];
        }

        $zonasAgrupadas[$chaveZona]['qtd_secoes']++;
        $zonasAgrupadas[$chaveZona]['total_votos'] += $votos;
        $zonasAgrupadas[$chaveZona]['secoes_detalhe'][] = [
            'municipio'   => $mun,
            'numeroZona'  => $zona,
            'numeroSecao' => $secao,
            'nomeLocal'   => $nomeLocal,
            'endereco'    => $endereco,
            'bairro'      => $bairro,
            'total_votos' => $votos,
        ];
    }
    // ================================

    // Aplica filtros de HAVING (min_votos e min_secoes) no nível da Zona
    $minVotosInt  = ($minVotos !== '') ? (int)$minVotos : 0;
    $minSecoesInt = ($minSecoes !== '') ? (int)$minSecoes : 0;

    foreach ($zonasAgrupadas as $z) {
        if ($minVotosInt > 0 && $z['total_votos'] < $minVotosInt) {
            continue;
        }
        if ($minSecoesInt > 0 && $z['qtd_secoes'] < $minSecoesInt) {
            continue;
        }

        //$z['secoes'] = implode(', ', $z['secoes_lista']);
        $totaisPorZona[] = $z;
    }

    // Ordenação das zonas conforme o filtro $ordem
    usort($totaisPorZona, function (array $a, array $b) use ($ordem): int {
        switch ($ordem) {
            case 'zona':
                $cmp = (int)$a['numeroZona'] <=> (int)$b['numeroZona'];
                return $cmp !== 0 ? $cmp : strcmp($a['municipio'], $b['municipio']);

            case 'votos':
                $cmp = $b['total_votos'] <=> $a['total_votos'];
                if ($cmp !== 0) {
                    return $cmp;
                }
                $cmpMun = strcmp($a['municipio'], $b['municipio']);
                return $cmpMun !== 0 ? $cmpMun : ((int)$a['numeroZona'] <=> (int)$b['numeroZona']);

            case 'secoes':
                $cmp = $b['qtd_secoes'] <=> $a['qtd_secoes'];
                if ($cmp !== 0) {
                    return $cmp;
                }
                $cmpMun = strcmp($a['municipio'], $b['municipio']);
                return $cmpMun !== 0 ? $cmpMun : ((int)$a['numeroZona'] <=> (int)$b['numeroZona']);

            case 'municipio':
            default:
                $cmpMun = strcmp($a['municipio'], $b['municipio']);
                return $cmpMun !== 0 ? $cmpMun : ((int)$a['numeroZona'] <=> (int)$b['numeroZona']);
        }
    });

    // Mantém $linhas apontando para $totaisPorZona para compatibilidade com seu layout
    $linhas = $totaisPorZona;

    // Consolida totais por Município, por Seção, Hierarquia e Totais Gerais
    $zonasSet = [];

    foreach ($totaisPorZona as $z) {
        $mun = $z['municipio'];

        if (!isset($totaisPorMunicipio[$mun])) {
            $totaisPorMunicipio[$mun] = [
                'municipio'   => $mun,
                'qtd_zonas'   => 0,
                'qtd_secoes'  => 0,
                'total_votos' => 0,
            ];
        }

        $totaisPorMunicipio[$mun]['qtd_zonas']++;
        $totaisPorMunicipio[$mun]['qtd_secoes']  += $z['qtd_secoes'];
        $totaisPorMunicipio[$mun]['total_votos'] += $z['total_votos'];

        if (!isset($hierarquia[$mun])) {
            $hierarquia[$mun] = [
                'municipio'   => $mun,
                'qtd_zonas'   => 0,
                'qtd_secoes'  => 0,
                'total_votos' => 0,
                'zonas'       => [],
            ];
        }

        $hierarquia[$mun]['qtd_zonas']++;
        $hierarquia[$mun]['qtd_secoes']  += $z['qtd_secoes'];
        $hierarquia[$mun]['total_votos'] += $z['total_votos'];
        $hierarquia[$mun]['zonas'][]      = $z;

        foreach ($z['secoes_detalhe'] as $sec) {
            $totaisPorSecao[] = $sec;
        }

        $zonasSet[(string)$z['numeroZona']] = true;
        $totalSecoes += $z['qtd_secoes'];
        $totalVotos  += $z['total_votos'];
    }

    $qtdMunicipios  = count($totaisPorMunicipio);
    $totalZonas     = count($zonasSet);
    $totalRegistros = count($linhas);
}

// ============================================================
// OPÇÕES DOS FILTROS
// ============================================================
$anos = $pdo->query("
    SELECT DISTINCT ano
    FROM votos
    WHERE ano > 0
    ORDER BY ano DESC
")->fetchAll(PDO::FETCH_COLUMN);

$municipiosLista = $pdo->query("
    SELECT DISTINCT nomeMunicipio
    FROM votos
    WHERE nomeMunicipio IS NOT NULL
      AND nomeMunicipio <> ''
    ORDER BY nomeMunicipio
")->fetchAll(PDO::FETCH_COLUMN);

if ($ano !== '') {
    $stmt = $pdo->prepare("
        SELECT DISTINCT nomeCandidatoResp
        FROM votos
        WHERE ano = :ano
          AND nomeCandidatoResp IS NOT NULL
          AND nomeCandidatoResp <> ''
        ORDER BY nomeCandidatoResp
    ");
    $stmt->execute([':ano' => (int)$ano]);
    $candidatosLista = $stmt->fetchAll(PDO::FETCH_COLUMN);
} else {
    $candidatosLista = $pdo->query("
        SELECT DISTINCT nomeCandidatoResp
        FROM votos
        WHERE nomeCandidatoResp IS NOT NULL
          AND nomeCandidatoResp <> ''
        ORDER BY nomeCandidatoResp
    ")->fetchAll(PDO::FETCH_COLUMN);
}

$urlPagina = (string)($_SERVER['PHP_SELF'] ?? '');
// ====================================================================
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Municípios, zonas e seções</title>

<link
    href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css"
    rel="stylesheet"
>

<style>
    * {
        box-sizing: border-box;
    }

    body {
        font-family: Arial, sans-serif;
        margin: 20px;
        background: #f7f7f7;
        color: #333;
    }

    h1 {
        margin: 8px 0 6px;
        color: #333;
    }

    h2 {
        margin-top: 28px;
    }

    .link-voltar {
        display: inline-block;
        margin-bottom: 15px;
        color: #0069d9;
        text-decoration: none;
    }

    .link-voltar:hover {
        text-decoration: underline;
    }

    .barra-usuario {
        background: #fff;
        padding: 10px 16px;
        border-radius: 6px;
        box-shadow: 0 1px 3px rgba(0, 0, 0, .08);
        display: flex;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
        font-size: 13.5px;
        margin-bottom: 18px;
        border-left: 5px solid #6c757d;
    }

    .barra-usuario.admin {
        border-left-color: #ffc107;
    }

    .barra-usuario.super {
        border-left-color: #dc3545;
    }

    .nome-user {
        font-weight: bold;
    }

    .saudacao {
        color: #888;
        margin-right: 3px;
    }

    .perfil-tag,
    .badge-admin,
    .badge-super,
    .badge-visitante {
        display: inline-flex;
        align-items: center;
        border-radius: 12px;
        font-size: 11px;
        font-weight: bold;
        padding: 3px 10px;
    }

    .perfil-tag {
        background: #e6f0fa;
        color: #0069d9;
    }

    .perfil-tag.perfil-super {
        background: #dc3545;
        color: #fff;
    }

    .perfil-tag.perfil-admin {
        background: #fff3cd;
        color: #856404;
    }

    .perfil-tag.perfil-consulta {
        background: #e6f0fa;
        color: #0069d9;
    }

    .badge-admin {
        background: #fff3cd;
        color: #856404;
    }

    .badge-super {
        background: #dc3545;
        color: #fff;
    }

    .badge-visitante {
        background: #e9ecef;
        color: #495057;
    }

    .descricao {
        color: #666;
        font-size: 13px;
        line-height: 1.5;
        margin-bottom: 18px;
    }

    form {
        background: #fff;
        padding: 15px;
        border-radius: 8px;
        box-shadow: 0 1px 3px rgba(0, 0, 0, .1);
        margin-bottom: 20px;
    }

    .filtros {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 10px;
    }

    .filtros label {
        font-weight: bold;
        font-size: 13px;
    }

    .filtros select,
    .filtros input,
    .filtros button,
    .btn-limpar {
        min-height: 36px;
        padding: 6px 9px;
        border-radius: 4px;
        font-family: inherit;
        font-size: 14px;
    }

    .filtros select,
    .filtros input {
        border: 1px solid #ccc;
        background: #fff;
    }

    .filtros input[type="number"] {
        width: 110px;
    }

    .btn-consultar {
        background: #0069d9;
        color: #fff;
        border: 0;
        cursor: pointer;
        font-weight: bold;
        padding: 7px 14px;
    }

    .btn-consultar:hover {
        background: #0053b3;
    }

    .btn-limpar {
        display: inline-flex;
        align-items: center;
        background: #6c757d;
        color: #fff;
        text-decoration: none;
        padding: 7px 14px;
    }

    .btn-limpar:hover {
        background: #5a6268;
    }

    #ano + .select2-container {
        min-width: 110px;
    }

    #municipio + .select2-container {
        min-width: 220px;
        max-width: 320px;
    }

    #candidato + .select2-container {
        min-width: 260px;
        max-width: 380px;
    }

    .select2-container--default .select2-selection--single {
        height: 36px;
        padding: 3px 6px;
        border: 1px solid #ccc;
        border-radius: 4px;
        background: #fff;
    }

    .select2-container--default
    .select2-selection--single
    .select2-selection__rendered {
        line-height: 28px;
        color: #333;
    }

    .select2-container--default
    .select2-selection--single
    .select2-selection__arrow {
        height: 34px;
    }

    .kpis {
        display: flex;
        gap: 15px;
        flex-wrap: wrap;
        margin-bottom: 20px;
    }

    .kpi {
        background: #fff;
        border-radius: 8px;
        padding: 14px 20px;
        box-shadow: 0 1px 3px rgba(0, 0, 0, .1);
        min-width: 160px;
        border-left: 5px solid #0069d9;
    }

    .kpi .rotulo {
        font-size: 11px;
        text-transform: uppercase;
        color: #666;
        letter-spacing: 1px;
    }

    .kpi .valor {
        font-size: 25px;
        font-weight: bold;
        color: #0069d9;
        margin-top: 3px;
    }

    .kpi.verde {
        border-left-color: #28a745;
    }

    .kpi.verde .valor {
        color: #28a745;
    }

    .kpi.roxo {
        border-left-color: #6f42c1;
    }

    .kpi.roxo .valor {
        color: #6f42c1;
    }

    .kpi.laranja {
        border-left-color: #fd7e14;
    }

    .kpi.laranja .valor {
        color: #fd7e14;
    }

    .kpi.cinza {
        border-left-color: #6c757d;
    }

    .kpi.cinza .valor {
        color: #6c757d;
    }

    .tabela-wrap {
        overflow-x: auto;
        background: #fff;
        border-radius: 6px;
    }

    table {
        border-collapse: collapse;
        width: 100%;
        min-width: 760px;
        background: #fff;
        margin-bottom: 15px;
    }

    th,
    td {
        border: 1px solid #ddd;
        padding: 9px 10px;
        text-align: left;
        vertical-align: top;
    }

    th {
        background: #0069d9;
        color: #fff;
        font-size: 13px;
    }

    tbody tr:nth-child(even) {
        background: #f2f2f2;
    }

    tfoot td {
        font-weight: bold;
        background: #e6f0fa;
    }

    .num {
        text-align: right;
        white-space: nowrap;
    }

    .zona-tag {
        display: inline-block;
        background: #0069d9;
        color: #fff;
        padding: 3px 12px;
        border-radius: 12px;
        font-weight: bold;
        font-size: 14px;
        font-family: monospace;
        letter-spacing: 1px;
        white-space: nowrap;
    }

    .lista-secoes {
        min-width: 220px;
        line-height: 1.6;
        overflow-wrap: anywhere;
    }

    .aviso {
        background: #fff3cd;
        border-left: 5px solid #ffc107;
        padding: 12px 16px;
        border-radius: 6px;
        margin-bottom: 20px;
    }

    @media (max-width: 600px) {
        body {
            margin: 12px;
        }

        .filtros {
            align-items: stretch;
        }

        .filtros label {
            width: 100%;
            margin-top: 4px;
        }

        .filtros select,
        .filtros input,
        .filtros button,
        .btn-limpar {
            width: 100%;
        }

        #ano + .select2-container,
        #municipio + .select2-container,
        #candidato + .select2-container {
            width: 100% !important;
            max-width: none;
        }
    }


.rodape-sistema {
    margin-top: 40px;
    padding: 18px 20px;
    border-top: 1px solid #e2e8f0;
    background-color: #f8fafc;
    color: #475569;
    font-size: 13px;
    text-align: center;
    border-radius: 0 0 8px 8px;
}

.rodape-sistema strong {
    color: #1e293b;
}

.rodape-sistema a {
    color: #2563eb;
    text-decoration: none;
}

.rodape-sistema a:hover {
    text-decoration: underline;
}

.rodape-sep {
    margin: 0 8px;
    color: #cbd5e1;
}

</style>
</head>

<body>

<a href="consultar.php" class="link-voltar">&larr; Voltar para a consulta</a>

<div class="barra-usuario <?= $isAdmin ? ($ehSuper ? 'super' : 'admin') : '' ?>">
    <span>
        👤 <span class="saudacao">Olá,</span>
        <span class="nome-user"><?= esc($usuario['nome'] ?? '—') ?></span>
    </span>

    <span class="perfil-tag <?= esc($classePerfil) ?>">
        <?= esc($rotuloPerfil) ?>
    </span>

    <?php if ($isAdmin): ?>
        <span class="<?= $ehSuper ? 'badge-super' : 'badge-admin' ?>">
            <?= $ehSuper ? '🔓 superadmin' : '🔓 administrador' ?>
        </span>
    <?php elseif ($ehAdmin && !$ehDono): ?>
        <span class="badge-visitante">👁️ admin (sem autorização para excluir)</span>
    <?php else: ?>
        <span class="badge-visitante">👁️ visitante</span>
    <?php endif; ?>
</div>

<h1>Municípios, zonas e seções</h1>

<div class="descricao">
    Selecione <strong>pelo menos 2 filtros</strong> (ex.: Ano e Município, ou Ano e Candidato)
    para visualizar o total de votos do município, os totais por zonas e os totais por seções.
</div>

<form method="get" action="<?= esc($urlPagina) ?>" id="form-filtros">
    <div class="filtros">

        <label for="ano">Ano:</label>
        <select name="ano" id="ano">
            <option value="">Todos</option>
            <?php foreach ($anos as $a): ?>
                <option value="<?= (int)$a ?>"
                    <?= ((string)$a === $ano) ? 'selected' : '' ?>>
                    <?= (int)$a ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="municipio">Município:</label>
        <select name="municipio" id="municipio">
            <option value="">Todos</option>
            <?php foreach ($municipiosLista as $m): ?>
                <option value="<?= esc($m) ?>"
                    <?= ((string)$m === $municipio) ? 'selected' : '' ?>>
                    <?= esc($m) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="candidato">Candidato:</label>
        <select name="candidato" id="candidato">
            <option value="">Todos</option>
            <?php foreach ($candidatosLista as $c): ?>
                <option value="<?= esc($c) ?>"
                    <?= ((string)$c === $candidato) ? 'selected' : '' ?>>
                    <?= esc($c) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="min_votos">Mín. votos:</label>
        <input
            type="number"
            name="min_votos"
            id="min_votos"
            min="0"
            step="1"
            placeholder="Ex.: 100"
            value="<?= esc($minVotos) ?>"
        >

        <label for="min_secoes">Mín. seções:</label>
        <input
            type="number"
            name="min_secoes"
            id="min_secoes"
            min="0"
            step="1"
            placeholder="Ex.: 5"
            value="<?= esc($minSecoes) ?>"
        >

        <label for="ordem">Ordenar por:</label>
        <select name="ordem" id="ordem">
            <option value="municipio" <?= $ordem === 'municipio' ? 'selected' : '' ?>>
                Município / zona
            </option>
            <option value="zona" <?= $ordem === 'zona' ? 'selected' : '' ?>>
                Zona
            </option>
            <option value="votos" <?= $ordem === 'votos' ? 'selected' : '' ?>>
                Mais votos
            </option>
            <option value="secoes" <?= $ordem === 'secoes' ? 'selected' : '' ?>>
                Mais seções
            </option>
        </select>

        <button type="submit" class="btn-consultar">Consultar</button>
        <a href="<?= esc($urlPagina) ?>" class="btn-limpar">Limpar</a>
    </div>
</form>

<?php if (!$filtrosSuficientes): ?>

    <div class="aviso">
        Selecione <strong>pelo menos dois campos de filtro</strong> (por exemplo: <em>Ano</em> e <em>Município</em>) para exibir os resultados.
    </div>

<?php elseif (!$linhas): ?>

    <div class="aviso">
        Nenhum município, zona ou seção foi encontrado para os filtros selecionados.
    </div>

<?php else: ?>

    <div class="kpis">
        <div class="kpi">
            <div class="rotulo">Municípios</div>
            <div class="valor"><?= number_format($qtdMunicipios, 0, ',', '.') ?></div>
        </div>

        <div class="kpi roxo">
            <div class="rotulo">Zonas</div>
            <div class="valor"><?= number_format($totalZonas, 0, ',', '.') ?></div>
        </div>

        <div class="kpi cinza">
            <div class="rotulo">Seções</div>
            <div class="valor"><?= number_format($totalSecoes, 0, ',', '.') ?></div>
        </div>

        <div class="kpi verde">
            <div class="rotulo">Total de Votos</div>
            <div class="valor"><?= number_format($totalVotos, 0, ',', '.') ?></div>
        </div>
    </div>

    <!-- ============================================================
         1. TOTAL DE VOTOS DO(S) MUNICÍPIO(S)
         ============================================================ -->
    <h2>1. Total de votos por município</h2>

    <div class="tabela-wrap">
        <table>
            <thead>
                <tr>
                    <th style="width:50px;">#</th>
                    <th>Município</th>
                    <th class="num" style="width:120px;">Qtd. zonas</th>
                    <th class="num" style="width:120px;">Qtd. seções</th>
                    <th class="num" style="width:140px;">Total de votos</th>
                </tr>
            </thead>

            <tbody>
                <?php $posMun = 1; foreach ($totaisPorMunicipio as $mun): ?>
                    <tr>
                        <td><?= $posMun++ ?></td>
                        <td><strong><?= esc($mun['municipio']) ?></strong></td>
                        <td class="num"><?= number_format((int)$mun['qtd_zonas'], 0, ',', '.') ?></td>
                        <td class="num"><?= number_format((int)$mun['qtd_secoes'], 0, ',', '.') ?></td>
                        <td class="num">
                            <strong><?= number_format((int)$mun['total_votos'], 0, ',', '.') ?></strong>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>

            <tfoot>
                <tr>
                    <td colspan="2">
                        Total geral — <?= number_format($qtdMunicipios, 0, ',', '.') ?> município(s)
                    </td>
                    <td class="num"><?= number_format($totalZonas, 0, ',', '.') ?></td>
                    <td class="num"><?= number_format($totalSecoes, 0, ',', '.') ?></td>
                    <td class="num"><?= number_format($totalVotos, 0, ',', '.') ?></td>
                </tr>
            </tfoot>
        </table>
    </div>

    <!-- ============================================================
         2. TOTAIS POR ZONAS (SEM LISTA DE SEÇÕES)
         ============================================================ -->
    <h2>2. Totais por zonas</h2>

    <div class="tabela-wrap">
        <table>
            <thead>
                <tr>
                    <th style="width:50px;">#</th>
                    <th>Município</th>
                    <th style="width:90px;">Zona</th>
                    <th class="num" style="width:130px;">Qtd. seções</th>
                    <th class="num" style="width:140px;">Total de votos</th>
                </tr>
            </thead>

            <tbody>
                <?php $pos = 1; foreach ($totaisPorZona as $linha): ?>
                    <tr>
                        <td><?= $pos++ ?></td>

                        <td>
                            <?= esc($linha['municipio']) ?>
                        </td>

                        <td>
                            <span class="zona-tag">
                                <?= fmtZona3($linha['numeroZona']) ?>
                            </span>
                        </td>

                        <td class="num">
                            <?= number_format((int)$linha['qtd_secoes'], 0, ',', '.') ?>
                        </td>

                        <td class="num">
                            <strong>
                                <?= number_format((int)$linha['total_votos'], 0, ',', '.') ?>
                            </strong>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>

            <tfoot>
                <tr>
                    <td colspan="3">
                        Totais — <?= number_format($qtdMunicipios, 0, ',', '.') ?>
                        município(s) e <?= number_format($totalZonas, 0, ',', '.') ?>
                        zona(s)
                    </td>
                    <td class="num">
                        <?= number_format($totalSecoes, 0, ',', '.') ?>
                    </td>
                    <td class="num">
                        <?= number_format($totalVotos, 0, ',', '.') ?>
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>

    <!-- ============================================================
         3. TOTAIS POR SEÇÕES
         ============================================================ -->
   <!-- ============================================================
         3. TOTAIS POR SEÇÕES (COM LOCAL E ENDEREÇO)
         ============================================================ -->
    <h2>3. Totais por seções</h2>

    <div class="tabela-wrap">
        <table>
            <thead>
                <tr>
                    <th style="width:50px;">#</th>
                    <th>Município</th>
                    <th style="width:80px;">Zona</th>
                    <th style="width:90px;">Seção</th>
                    <th>Local de votação / Endereço</th>
                    <th class="num" style="width:130px;">Total de votos</th>
                </tr>
            </thead>

            <tbody>
                <?php $posSec = 1; foreach ($totaisPorSecao as $sec): ?>
                    <?php
                        $partesEnd = array_filter([
                            $sec['endereco'] ?? '',
                            $sec['bairro'] ?? '',
                        ]);
                        $textoEndereco = implode(' — ', $partesEnd);
                    ?>
                    <tr>
                        <td><?= $posSec++ ?></td>

                        <td>
                            <?= esc($sec['municipio']) ?>
                        </td>

                        <td>
                            <span class="zona-tag">
                                <?= fmtZona3($sec['numeroZona']) ?>
                            </span>
                        </td>

                        <td>
                            <strong><?= fmtSecao4($sec['numeroSecao']) ?></strong>
                        </td>

                        <td>
                            <?php if (($sec['nomeLocal'] ?? '') !== ''): ?>
                                <strong><?= esc($sec['nomeLocal']) ?></strong><br>
                            <?php endif; ?>
                            <?php if ($textoEndereco !== ''): ?>
                                <small><?= esc($textoEndereco) ?></small>
                            <?php elseif (($sec['nomeLocal'] ?? '') === ''): ?>
                                <small>—</small>
                            <?php endif; ?>
                        </td>

                        <td class="num">
                            <strong>
                                <?= number_format((int)$sec['total_votos'], 0, ',', '.') ?>
                            </strong>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>

            <tfoot>
                <tr>
                    <td colspan="5">
                        Total geral — <?= number_format($totalSecoes, 0, ',', '.') ?> seção(ões)
                    </td>
                    <td class="num">
                        <?= number_format($totalVotos, 0, ',', '.') ?>
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>

<?php endif; ?>

<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/i18n/pt-BR.js"></script>

<script>
(function () {
    if (typeof jQuery === 'undefined' || typeof jQuery.fn.select2 === 'undefined') {
        return;
    }

    function removerAcentos(texto) {
        return texto.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }

    function matcherSemAcento(params, data) {
        if (jQuery.trim(params.term) === '') {
            return data;
        }

        const termo = removerAcentos(params.term.toLowerCase());
        const texto = removerAcentos((data.text || '').toLowerCase());

        return texto.indexOf(termo) > -1 ? data : null;
    }

    function iniciarSelect2(seletor, placeholder) {
        const $campo = jQuery(seletor);

        if (!$campo.length) {
            return;
        }

        $campo.select2({
            language: 'pt-BR',
            placeholder: placeholder,
            allowClear: true,
            width: 'resolve',
            matcher: matcherSemAcento
        });
    }

    iniciarSelect2('#ano', 'Todos os anos');
    iniciarSelect2('#municipio', 'Buscar município...');
    iniciarSelect2('#candidato', 'Buscar candidato...');
    iniciarSelect2('#ordem', 'Ordenar por...');

    // Recarrega a lista de candidatos ao trocar o ano.
    jQuery('#ano').on('change', function () {
        jQuery('#candidato').val('');
        document.getElementById('form-filtros').submit();
    });
})();
</script>

</body>
<footer class="rodape-sistema">
    <strong>Sys-Eleicoes</strong>
    <span class="rodape-sep">|</span>
    Desenvolvido por <strong>Valter Barreto</strong>
    <span class="rodape-sep">|</span>
    <a href="https://wa.me/5581988421455" target="_blank" rel="noopener noreferrer">📱 (81) 98842-1455</a>
    <span class="rodape-sep">|</span>
    <a href="mailto:valterpb@gmail.com">✉️ valterpb@gmail.com</a>
</footer>
</html>
