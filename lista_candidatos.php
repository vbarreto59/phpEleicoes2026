<?php
// ------------------------------------------------------------
// lista_candidatos.php
// Lista todos os candidatos cadastrados (agrupados por ano/número)
// com opção de comparar a quantidade de votos por município.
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

// ------------------------------------------------------------
// Fallback: usuário logado
// ------------------------------------------------------------
if (!isset($__u)) {
    if (function_exists('usuarioLogado')) {
        $__u = usuarioLogado();
    } else {
        $__u = [
            'nome'   => $_SESSION['usuario_nome']   ?? '—',
            'login'  => $_SESSION['usuario_login']  ?? '',
            'perfil' => $_SESSION['usuario_perfil'] ?? '',
        ];
    }
}
$__perfil       = strtolower(trim((string)($__u['perfil'] ?? '')));
$__ehSuper      = ($__perfil === 'superadmin' || $__perfil === 'super');
$__ehAdminNivel = ($__perfil === 'admin' || $__perfil === 'administrador');

$__loginLower = mb_strtolower(trim((string)($__u['login'] ?? '')), 'UTF-8');
$__nomeLower  = mb_strtolower(trim((string)($__u['nome']  ?? '')), 'UTF-8');
$__loginsDono = ['barreto', 'vbarreto'];
$__nomesDono  = ['barreto', 'valter barreto'];
$__ehDono = in_array($__loginLower, $__loginsDono, true)
         || in_array($__nomeLower,  $__nomesDono,  true);

$__ehAdmin = ($__ehSuper || $__ehAdminNivel);
$isAdmin   = ($__ehAdmin && $__ehDono);

if ($__ehSuper) {
    $__classePerfil = 'super'; $__rotuloPerfil = 'SUPERADMIN';
} elseif ($__ehAdminNivel) {
    $__classePerfil = 'admin'; $__rotuloPerfil = 'ADMIN';
} else {
    $__classePerfil = 'visitante'; $__rotuloPerfil = 'VISITANTE';
}

// ============================================================
// DETECÇÃO DE ESTRUTURAS
// ============================================================
$colunasVotos = [];
foreach ($pdo->query("SHOW COLUMNS FROM votos") as $c) {
    $colunasVotos[] = $c['Field'];
}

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
        $field = $c['Field']; $type = strtolower($c['Type']);
        if (in_array($field, ['numeroZona','numeroSecao','id'], true)) continue;
        if (str_contains($type,'int') || str_contains($type,'decimal')
            || str_contains($type,'float') || str_contains($type,'double')) {
            $COL_VOTOS = $field; break;
        }
    }
}
if ($COL_VOTOS === null) die("Não foi possível detectar a coluna de votos em `votos`.");

$temTipoVotavel = in_array('cdTipoVotavel', $colunasVotos, true);
$temCargoNome   = in_array('nomeCargoPerg', $colunasVotos, true);
$temZona        = in_array('numeroZona',    $colunasVotos, true);
$temSecao       = in_array('numeroSecao',   $colunasVotos, true);
$temMunicipio   = in_array('nomeMunicipio', $colunasVotos, true);

// Verifica tabelas de coordenadores e lideranças
$temCoordenadores = false;
$temLiderancas    = false;
try { $pdo->query("SELECT 1 FROM coordenadores LIMIT 1"); $temCoordenadores = true; } catch (Exception $e) {}
try { $pdo->query("SELECT 1 FROM liderancas LIMIT 1");    $temLiderancas    = true; } catch (Exception $e) {}

// Helpers
function fmtNum(int|float|null $n): string {
    return $n === null ? '—' : number_format((float)$n, 0, ',', '.');
}
function fmtPct(float $p): string {
    return number_format($p, 1, ',', '.') . '%';
}

// ============================================================
// FILTROS
// ============================================================
$filtroAno   = (int)($_GET['ano']   ?? 0);
$filtroCargo = trim((string)($_GET['cargo'] ?? ''));
$filtroBusca = trim((string)($_GET['busca'] ?? ''));

// Candidatos selecionados para comparação (formato: "ano-numero", ex.: "2022-2222")
$compararRaw = $_GET['comparar'] ?? [];
if (!is_array($compararRaw)) $compararRaw = [];
$selecionados = [];
foreach ($compararRaw as $item) {
    if (preg_match('/^(\d+)-(\d+)$/', trim((string)$item), $m)) {
        $chave = (int)$m[1] . '-' . (int)$m[2];
        $selecionados[$chave] = [
            'ano'    => (int)$m[1],
            'numero' => (int)$m[2],
            'chave'  => $chave,
        ];
    }
}

// Lista de anos
$listaAnos = $pdo->query(
    "SELECT DISTINCT ano FROM votos WHERE ano > 0 ORDER BY ano DESC"
)->fetchAll(PDO::FETCH_COLUMN);

// Lista de cargos
$listaCargos = [];
if ($temCargoNome) {
    $sqlCargos = "SELECT DISTINCT nomeCargoPerg FROM votos WHERE nomeCargoPerg <> ''";
    $parsCargo = [];
    if ($filtroAno > 0) {
        $sqlCargos .= " AND ano = :ano";
        $parsCargo[':ano'] = $filtroAno;
    }
    $sqlCargos .= " ORDER BY nomeCargoPerg";
    $stmtC = $pdo->prepare($sqlCargos);
    $stmtC->execute($parsCargo);
    $listaCargos = $stmtC->fetchAll(PDO::FETCH_COLUMN);
}

// ============================================================
// CONSULTA DE CANDIDATOS
// ============================================================
$where  = ["v.numero > 0", "v.nomeCandidatoResp <> ''"];
$params = [];

if ($temTipoVotavel) {
    $where[] = "v.cdTipoVotavel = 1";
}
if ($filtroAno > 0) {
    $where[] = "v.ano = :ano";
    $params[':ano'] = $filtroAno;
}
if ($filtroCargo !== '' && $temCargoNome) {
    $where[] = "v.nomeCargoPerg = :cargo";
    $params[':cargo'] = $filtroCargo;
}
if ($filtroBusca !== '') {
    $where[] = "(v.nomeCandidatoResp LIKE :busca OR CAST(v.numero AS CHAR) LIKE :busca)";
    $params[':busca'] = '%' . $filtroBusca . '%';
}

$whereStr = 'WHERE ' . implode(' AND ', $where);

$selCargo  = $temCargoNome ? "MIN(v.nomeCargoPerg)" : "''";
$selZonas  = $temZona ? "COUNT(DISTINCT v.numeroZona)" : "0";
$selSecoes = ($temZona && $temSecao) ? "COUNT(DISTINCT CONCAT(v.numeroZona, '-', v.numeroSecao))" : "0";

$subCoords = $temCoordenadores
    ? "(SELECT COUNT(*) FROM coordenadores c WHERE c.ano_campanha = v.ano AND c.numero_candidato = v.numero)"
    : "0";

$subLideres = ($temCoordenadores && $temLiderancas)
    ? "(SELECT COUNT(*) FROM liderancas l
          INNER JOIN coordenadores c ON c.id = l.coordenador_id
         WHERE c.ano_campanha = v.ano AND c.numero_candidato = v.numero)"
    : "0";

$sql = "
    SELECT v.ano,
           v.numero,
           MIN(v.nomeCandidatoResp) AS nome,
           $selCargo                AS cargo,
           $selZonas                AS qtd_zonas,
           $selSecoes               AS qtd_secoes,
           COALESCE(SUM(v.`$COL_VOTOS`), 0) AS total_votos,
           $subCoords               AS qtd_coords,
           $subLideres              AS qtd_lideres
      FROM votos v
      $whereStr
     GROUP BY v.ano, v.numero
     ORDER BY v.ano DESC, total_votos DESC, nome ASC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$candidatos = $stmt->fetchAll();

// Totais gerais dos candidatos exibidos
$totCandidatos = count($candidatos);
$totVotos      = 0;
$totCoords     = 0;
$totLideres    = 0;
foreach ($candidatos as $cand) {
    $totVotos   += (int)$cand['total_votos'];
    $totCoords  += (int)$cand['qtd_coords'];
    $totLideres += (int)$cand['qtd_lideres'];
}

// ============================================================
// COMPARAÇÃO DE VOTOS POR MUNICÍPIO
// ============================================================
$compCandidatos = [];
$compMunicipios = [];
$compTotaisCand = [];
$compTotalGeral = 0;

if ($temMunicipio && count($selecionados) >= 2) {
    $orParts = [];
    $compParams = [];
    $idx = 0;
    foreach ($selecionados as $sel) {
        $orParts[] = "(v.ano = :a$idx AND v.numero = :n$idx)";
        $compParams[":a$idx"] = $sel['ano'];
        $compParams[":n$idx"] = $sel['numero'];
        $idx++;
    }

    $wComp = [
        '(' . implode(' OR ', $orParts) . ')',
        "v.nomeMunicipio IS NOT NULL",
        "v.nomeMunicipio <> ''",
    ];
    if ($temTipoVotavel) {
        $wComp[] = "v.cdTipoVotavel = 1";
    }

    $sqlComp = "
        SELECT v.ano,
               v.numero,
               MIN(v.nomeCandidatoResp) AS nome,
               v.nomeMunicipio          AS municipio,
               COALESCE(SUM(v.`$COL_VOTOS`), 0) AS votos
          FROM votos v
         WHERE " . implode(' AND ', $wComp) . "
         GROUP BY v.ano, v.numero, v.nomeMunicipio
         ORDER BY v.nomeMunicipio ASC
    ";
    $stmtComp = $pdo->prepare($sqlComp);
    $stmtComp->execute($compParams);

    foreach ($stmtComp->fetchAll() as $row) {
        $chave = (int)$row['ano'] . '-' . (int)$row['numero'];
        $mun   = (string)$row['municipio'];
        $votos = (int)$row['votos'];

        if (!isset($compCandidatos[$chave])) {
            $compCandidatos[$chave] = [
                'chave'  => $chave,
                'ano'    => (int)$row['ano'],
                'numero' => (int)$row['numero'],
                'nome'   => (string)$row['nome'],
            ];
            $compTotaisCand[$chave] = 0;
        }
        $compMunicipios[$mun][$chave] = ($compMunicipios[$mun][$chave] ?? 0) + $votos;
        $compTotaisCand[$chave] += $votos;
        $compTotalGeral += $votos;
    }

    // Ordena os municípios pelo maior total somado dos candidatos comparados
    uksort($compMunicipios, function ($a, $b) use ($compMunicipios) {
        $sumA = array_sum($compMunicipios[$a]);
        $sumB = array_sum($compMunicipios[$b]);
        if ($sumA === $sumB) return strcmp($a, $b);
        return $sumB <=> $sumA;
    });

    // Ordena os candidatos comparados pelo maior total de votos
    uasort($compCandidatos, function ($a, $b) use ($compTotaisCand) {
        return ($compTotaisCand[$b['chave']] ?? 0) <=> ($compTotaisCand[$a['chave']] ?? 0);
    });
}

$temFiltro = ($filtroAno > 0 || $filtroCargo !== '' || $filtroBusca !== '');
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>Lista e Comparação de Candidatos</title>
<style>
    body { font-family: Arial, sans-serif; margin: 20px; background:#f7f7f7; color:#333; }
    h1 { color:#333; margin-bottom:4px; }
    h2.sec { font-size:17px; color:#6f42c1; margin:26px 0 10px; }
    .info-col { font-size:11px; color:#666; margin-bottom:16px; }
    .info-col code { background:#f4f4f4; padding:1px 5px; border-radius:3px; }

    .barra-usuario {
        display: flex; align-items: center; gap: 12px;
        background: #fff; padding: 10px 16px; border-radius: 8px;
        box-shadow: 0 1px 3px rgba(0,0,0,.08);
        margin-bottom: 18px; font-size: 13px;
    }
    .barra-usuario.super { border-left: 5px solid #6f42c1; }
    .barra-usuario.admin { border-left: 5px solid #0d6efd; }
    .nome-user { font-weight: 600; }
    .perfil-tag {
        background: #e9ecef; color: #495057;
        padding: 2px 10px; border-radius: 12px;
        font-size: 11px; font-weight: 600; text-transform: uppercase;
    }
    .perfil-tag.admin { background:#0d6efd; color:#fff; }
    .perfil-tag.super { background:#6f42c1; color:#fff; }
    .badge-super     { background:#6f42c1; color:#fff; padding:2px 10px; border-radius:12px; font-size:11px; }
    .badge-admin     { background:#0d6efd; color:#fff; padding:2px 10px; border-radius:12px; font-size:11px; }
    .badge-visitante { background:#e9ecef; color:#495057; padding:2px 10px; border-radius:12px; font-size:11px; }

    .filtros {
        background:#fff; border-radius:8px; padding:16px 20px;
        box-shadow:0 1px 3px rgba(0,0,0,.1); margin-bottom:20px;
        display:flex; gap:14px; flex-wrap:wrap; align-items:flex-end;
        border-left:5px solid #0069d9;
    }
    .filtros .campo { display:flex; flex-direction:column; min-width:180px; flex:1; }
    .filtros .campo label {
        font-size:11px; font-weight:bold; color:#555;
        text-transform:uppercase; letter-spacing:.5px; margin-bottom:4px;
    }
    .filtros .campo select,
    .filtros .campo input[type="text"] {
        padding:8px 10px; border:1px solid #ccc; border-radius:4px;
        font-size:13px; background:#fff; font-family:inherit; width:100%;
        box-sizing:border-box;
    }
    .filtros .campo select:focus,
    .filtros .campo input[type="text"]:focus {
        outline:none; border-color:#0069d9;
        box-shadow:0 0 0 2px rgba(0,105,217,.15);
    }
    .filtros .acoes { display:flex; gap:8px; align-items:flex-end; }
    .btn-filtrar {
        background:#0069d9; color:#fff; padding:8px 16px;
        border:none; border-radius:4px; cursor:pointer;
        font-size:13px; font-weight:bold; font-family:inherit;
    }
    .btn-filtrar:hover { background:#0053b3; }
    .btn-limpar {
        background:#fff; color:#666; border:1px solid #ccc;
        padding:8px 14px; border-radius:4px; cursor:pointer;
        font-size:13px; font-family:inherit; text-decoration:none;
        display:inline-flex; align-items:center;
    }
    .btn-limpar:hover { background:#f4f4f4; color:#333; }

    /* Barra de ação de comparação */
    .barra-comparar {
        background:#f3e8ff; border:1px solid #d8b4fe; border-left:5px solid #6f42c1;
        border-radius:8px; padding:12px 16px; margin-bottom:14px;
        display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;
    }
    .barra-comparar .txt { font-size:13px; color:#4c1d95; }
    .btn-comparar {
        background:#6f42c1; color:#fff; border:none; border-radius:5px;
        padding:8px 16px; font-size:13px; font-weight:bold; cursor:pointer;
    }
    .btn-comparar:hover { background:#59339d; }
    .btn-comparar:disabled { background:#b9a0e0; cursor:not-allowed; }

    .kpis { display:flex; gap:15px; flex-wrap:wrap; margin-bottom:18px; }
    .kpi {
        background:#fff; border-radius:8px; padding:14px 22px;
        box-shadow:0 1px 3px rgba(0,0,0,.1); min-width:165px;
        border-left:5px solid #6f42c1;
    }
    .kpi .rotulo { font-size:11px; text-transform:uppercase; color:#666; letter-spacing:1px; }
    .kpi .valor  { font-size:26px; font-weight:bold; color:#6f42c1; margin-top:4px; }
    .kpi.azul    { border-left-color:#0069d9; } .kpi.azul .valor  { color:#0069d9; }
    .kpi.teal    { border-left-color:#17a2b8; } .kpi.teal .valor  { color:#17a2b8; }
    .kpi.verde   { border-left-color:#28a745; } .kpi.verde .valor { color:#28a745; }

    table { border-collapse:collapse; width:100%; background:#fff; margin-bottom:15px; }
    th, td { border:1px solid #ddd; padding:9px 10px; text-align:left; vertical-align:middle; font-size:13px; }
    th { background:#6f42c1; color:#fff; }
    tr:nth-child(even) { background:#f9f9f9; }
    tr:hover { background:#f6f0ff; }
    tr.linha-total { background:#f6f0ff; font-weight:bold; }
    tr.linha-total td { border-top:2px solid #6f42c1; }
    td.lider-mun { background:#e8f8ee; color:#155724; font-weight:bold; }
    .num { text-align:right; } .centro { text-align:center; }

    .badge { display:inline-block; padding:2px 8px; border-radius:12px;
             font-size:11px; font-weight:bold; margin:1px 2px; }
    .badge-ano   { background:#ede7f6; color:#4527a0; }
    .badge-cand  { background:#e7d9ff; color:#4a1d96; }
    .badge-urnas { background:#d9edf7; color:#0c5460; }
    .badge-coord { background:#e6f0fa; color:#0069d9; }
    .badge-cargo { background:#f1f3f5; color:#495057; }
    .vazio { color:#999; font-style:italic; font-size:12px; }
    .sub-pct { display:block; font-size:11px; color:#666; font-weight:normal; margin-top:2px; }

    .chk-cand { width:16px; height:16px; cursor:pointer; accent-color:#6f42c1; }

    .link-voltar { display:inline-block; margin-bottom:15px; color:#0069d9; text-decoration:none; }
    .link-voltar:hover { text-decoration:underline; }

    .btn-imprimir { background:#0069d9; color:#fff; padding:8px 14px;
                    border-radius:4px; border:none; cursor:pointer;
                    font-size:14px; }
    .btn-imprimir:hover { background:#0053b3; }

    .card-comp {
        background:#fff; border-radius:8px; padding:18px 20px;
        box-shadow:0 1px 4px rgba(0,0,0,.1); margin-bottom:24px;
        border-top:4px solid #6f42c1; overflow-x:auto;
    }

    @media print {
        .no-print { display:none !important; }
        body { background:#fff; margin:0; }
        table { page-break-inside:auto; }
        tr    { page-break-inside:avoid; }
    }
</style>
</head>
<body>

<a href="index_card.php" class="link-voltar no-print">&larr; Voltar ao menu</a>

<h1>Lista e Comparação de Candidatos</h1>

<div class="barra-usuario <?= $__ehAdmin ? ($__ehSuper ? 'super' : 'admin') : '' ?>">
    <span>👤 <span class="nome-user"><?= htmlspecialchars($__u['nome'] ?? '—') ?></span></span>
    <span class="perfil-tag <?= htmlspecialchars($__classePerfil) ?>">
        <?= htmlspecialchars($__rotuloPerfil) ?>
    </span>
    <?php if ($isAdmin): ?>
        <span class="<?= $__ehSuper ? 'badge-super' : 'badge-admin' ?>">
            <?= $__ehSuper ? '🔓 superadmin' : '🔓 administrador' ?>
        </span>
    <?php elseif ($__ehAdmin && !$__ehDono): ?>
        <span class="badge-admin">🔓 admin</span>
    <?php else: ?>
        <span class="badge-visitante">👁️ visitante</span>
    <?php endif; ?>
</div>

<div style="display:flex; justify-content:space-between; align-items:flex-start;">
    <p class="info-col" style="margin-top:0;">
        Coluna de votos: <strong><?= htmlspecialchars($COL_VOTOS) ?></strong> ·
        Gerado em <?= date('d/m/Y H:i') ?>
    </p>
    <button class="btn-imprimir no-print" onclick="window.print()">🖨 Imprimir</button>
</div>

<!-- ============================================================
     FILTROS
     ============================================================ -->
<form class="filtros no-print" method="get" action="lista_candidatos.php">
    <div class="campo" style="max-width:170px;">
        <label for="f-ano">Ano</label>
        <select name="ano" id="f-ano" onchange="this.form.submit()">
            <option value="0">— Todos —</option>
            <?php foreach ($listaAnos as $a): ?>
                <option value="<?= (int)$a ?>" <?= ((int)$a === $filtroAno) ? 'selected' : '' ?>>
                    <?= (int)$a ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <?php if ($temCargoNome): ?>
    <div class="campo" style="max-width:240px;">
        <label for="f-cargo">Cargo</label>
        <select name="cargo" id="f-cargo" onchange="this.form.submit()">
            <option value="">— Todos os cargos —</option>
            <?php foreach ($listaCargos as $cg): ?>
                <option value="<?= htmlspecialchars($cg) ?>" <?= $filtroCargo === $cg ? 'selected' : '' ?>>
                    <?= htmlspecialchars($cg) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php endif; ?>

    <div class="campo">
        <label for="f-busca">Buscar por nome ou número</label>
        <input type="text" name="busca" id="f-busca"
               value="<?= htmlspecialchars($filtroBusca) ?>"
               placeholder="Ex.: 2222 ou nome do candidato">
    </div>

    <div class="acoes">
        <button type="submit" class="btn-filtrar">🔍 Filtrar</button>
        <?php if ($temFiltro || !empty($selecionados)): ?>
            <a href="lista_candidatos.php" class="btn-limpar">Limpar</a>
        <?php endif; ?>
    </div>
</form>

<!-- ============================================================
     RESULTADO DA COMPARAÇÃO POR MUNICÍPIO
     ============================================================ -->
<?php if (!empty($compCandidatos) && !empty($compMunicipios)): ?>
<div class="card-comp" id="resultado-comparacao">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
        <h2 class="sec" style="margin:0;">📊 Comparação de votos por município</h2>
        <a href="lista_candidatos.php?<?= http_build_query(array_filter(['ano' => $filtroAno, 'cargo' => $filtroCargo, 'busca' => $filtroBusca])) ?>"
           class="btn-limpar no-print">✕ Fechar comparação</a>
    </div>

    <table>
        <thead>
            <tr>
                <th class="centro" style="width:45px;">#</th>
                <th>Município</th>
                <?php foreach ($compCandidatos as $cc): ?>
                    <th class="num" style="min-width:130px;">
                        <?= htmlspecialchars($cc['nome']) ?><br>
                        <small style="font-weight:normal; opacity:.9;">
                            <?= (int)$cc['ano'] ?> · Nº <?= (int)$cc['numero'] ?>
                        </small>
                    </th>
                <?php endforeach; ?>
                <th class="num" style="width:120px;">Total</th>
                <th class="num" style="width:110px;">Dif. (1º - 2º)</th>
            </tr>
        </thead>
        <tbody>
            <?php $posM = 1; foreach ($compMunicipios as $mun => $votosPorCand): ?>
                <?php
                $totalMun = array_sum($votosPorCand);
                $valores  = [];
                foreach ($compCandidatos as $cc) {
                    $valores[$cc['chave']] = (int)($votosPorCand[$cc['chave']] ?? 0);
                }
                $ordenados = $valores;
                arsort($ordenados);
                $valsArr   = array_values($ordenados);
                $maiorVoto = $valsArr[0] ?? 0;
                $segVoto   = $valsArr[1] ?? 0;
                $difMun    = $maiorVoto - $segVoto;
                ?>
                <tr>
                    <td class="centro"><?= $posM++ ?></td>
                    <td><strong><?= htmlspecialchars($mun) ?></strong></td>
                    <?php foreach ($compCandidatos as $cc):
                        $v   = $valores[$cc['chave']];
                        $pct = $totalMun > 0 ? ($v / $totalMun) * 100 : 0;
                        $ehLider = ($v > 0 && $v === $maiorVoto);
                    ?>
                        <td class="num <?= $ehLider ? 'lider-mun' : '' ?>">
                            <?= fmtNum($v) ?>
                            <span class="sub-pct"><?= fmtPct($pct) ?></span>
                        </td>
                    <?php endforeach; ?>
                    <td class="num"><strong><?= fmtNum($totalMun) ?></strong></td>
                    <td class="num"><?= fmtNum($difMun) ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="linha-total">
                <td colspan="2" style="text-align:right;">Total geral (<?= fmtNum(count($compMunicipios)) ?> municípios)</td>
                <?php foreach ($compCandidatos as $cc):
                    $tCand = (int)($compTotaisCand[$cc['chave']] ?? 0);
                    $pctT  = $compTotalGeral > 0 ? ($tCand / $compTotalGeral) * 100 : 0;
                ?>
                    <td class="num">
                        <?= fmtNum($tCand) ?>
                        <span class="sub-pct"><?= fmtPct($pctT) ?></span>
                    </td>
                <?php endforeach; ?>
                <td class="num"><?= fmtNum($compTotalGeral) ?></td>
                <td class="num">
                    <?php
                    $tOrd = array_values($compTotaisCand);
                    rsort($tOrd);
                    echo fmtNum(($tOrd[0] ?? 0) - ($tOrd[1] ?? 0));
                    ?>
                </td>
            </tr>
        </tbody>
    </table>
</div>
<?php endif; ?>

<!-- ============================================================
     KPIs
     ============================================================ -->
<div class="kpis">
    <div class="kpi">
        <div class="rotulo">Candidatos</div>
        <div class="valor"><?= fmtNum($totCandidatos) ?></div>
    </div>
    <div class="kpi teal">
        <div class="rotulo">Total de votos</div>
        <div class="valor"><?= fmtNum($totVotos) ?></div>
    </div>
    <?php if ($temCoordenadores): ?>
    <div class="kpi azul">
        <div class="rotulo">Coordenadores</div>
        <div class="valor"><?= fmtNum($totCoords) ?></div>
    </div>
    <?php endif; ?>
    <?php if ($temLiderancas): ?>
    <div class="kpi verde">
        <div class="rotulo">Lideranças</div>
        <div class="valor"><?= fmtNum($totLideres) ?></div>
    </div>
    <?php endif; ?>
</div>

<!-- ============================================================
     FORMULÁRIO DE SELEÇÃO E TABELA DE CANDIDATOS
     ============================================================ -->
<form method="get" action="lista_candidatos.php#resultado-comparacao" id="form-comparar">
    <input type="hidden" name="ano"   value="<?= (int)$filtroAno ?>">
    <input type="hidden" name="cargo" value="<?= htmlspecialchars($filtroCargo) ?>">
    <input type="hidden" name="busca" value="<?= htmlspecialchars($filtroBusca) ?>">

    <div class="barra-comparar no-print">
        <div class="txt" id="status-selecao">
            Selecione <strong>2 ou mais candidatos</strong> nos checkboxes abaixo para comparar os votos por município.
        </div>
        <button type="submit" class="btn-comparar" id="btn-comparar" disabled>
            ⚖️ Comparar municípios
        </button>
    </div>

    <table>
        <thead>
            <tr>
                <th class="centro no-print" style="width:45px;">
                    <input type="checkbox" id="chk-todos" class="chk-cand" title="Marcar/desmarcar todos">
                </th>
                <th class="centro" style="width:50px;">#</th>
                <th class="centro" style="width:75px;">Ano</th>
                <th class="centro" style="width:95px;">Número</th>
                <th>Candidato</th>
                <th>Cargo</th>
                <th class="centro" style="width:75px;">Zonas</th>
                <th class="centro" style="width:80px;">Seções</th>
                <th class="num" style="width:115px;">Total de Votos</th>
                <th class="centro" style="width:85px;">Coords.</th>
                <th class="centro" style="width:85px;">Líderes</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$candidatos): ?>
                <tr>
                    <td colspan="11" class="centro vazio" style="padding:22px;">
                        Nenhum candidato encontrado para os filtros selecionados.
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($candidatos as $i => $c): ?>
                    <?php
                    $chave   = (int)$c['ano'] . '-' . (int)$c['numero'];
                    $checked = isset($selecionados[$chave]) ? 'checked' : '';
                    ?>
                    <tr>
                        <td class="centro no-print">
                            <input type="checkbox"
                                   name="comparar[]"
                                   value="<?= htmlspecialchars($chave) ?>"
                                   class="chk-cand chk-item"
                                   <?= $checked ?>>
                        </td>
                        <td class="centro"><?= $i + 1 ?></td>
                        <td class="centro"><span class="badge badge-ano"><?= (int)$c['ano'] ?></span></td>
                        <td class="centro"><span class="badge badge-cand">Nº <?= (int)$c['numero'] ?></span></td>
                        <td><strong><?= htmlspecialchars($c['nome']) ?></strong></td>
                        <td>
                            <?= !empty($c['cargo'])
                                ? '<span class="badge badge-cargo">' . htmlspecialchars($c['cargo']) . '</span>'
                                : '<span class="vazio">—</span>' ?>
                        </td>
                        <td class="centro"><?= fmtNum($c['qtd_zonas']) ?></td>
                        <td class="centro"><?= fmtNum($c['qtd_secoes']) ?></td>
                        <td class="num"><span class="badge badge-urnas"><?= fmtNum($c['total_votos']) ?></span></td>
                        <td class="centro">
                            <?= (int)$c['qtd_coords'] > 0
                                ? '<span class="badge badge-coord">' . fmtNum($c['qtd_coords']) . '</span>'
                                : '<span class="vazio">0</span>' ?>
                        </td>
                        <td class="centro">
                            <?= (int)$c['qtd_lideres'] > 0
                                ? fmtNum($c['qtd_lideres'])
                                : '<span class="vazio">0</span>' ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <tr class="linha-total">
                    <td colspan="8" style="text-align:right;">Total geral</td>
                    <td class="num"><?= fmtNum($totVotos) ?></td>
                    <td class="centro"><?= fmtNum($totCoords) ?></td>
                    <td class="centro"><?= fmtNum($totLideres) ?></td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</form>

<p style="font-size:11px; color:#888; margin-top:30px; text-align:center;">
    Relatório gerado automaticamente · <?= date('d/m/Y \à\s H:i') ?>
</p>

<script>
(function () {
    const chkTodos = document.getElementById('chk-todos');
    const chkItens = document.querySelectorAll('.chk-item');
    const btnComp  = document.getElementById('btn-comparar');
    const statusEl = document.getElementById('status-selecao');

    function atualizarEstado() {
        const marcados = Array.from(chkItens).filter(el => el.checked).length;
        if (btnComp) btnComp.disabled = (marcados < 2);
        if (statusEl) {
            if (marcados === 0) {
                statusEl.innerHTML = 'Selecione <strong>2 ou mais candidatos</strong> nos checkboxes abaixo para comparar os votos por município.';
            } else if (marcados === 1) {
                statusEl.innerHTML = '<strong>1 candidato</strong> selecionado. Marque pelo menos mais 1 para comparar.';
            } else {
                statusEl.innerHTML = '<strong>' + marcados + ' candidatos</strong> selecionados para comparação.';
            }
        }
        if (chkTodos && chkItens.length > 0) {
            chkTodos.checked = (marcados === chkItens.length);
            chkTodos.indeterminate = (marcados > 0 && marcados < chkItens.length);
        }
    }

    chkItens.forEach(el => el.addEventListener('change', atualizarEstado));

    if (chkTodos) {
        chkTodos.addEventListener('change', function () {
            chkItens.forEach(el => { el.checked = this.checked; });
            atualizarEstado();
        });
    }

    atualizarEstado();
})();
</script>

</body>
</html>