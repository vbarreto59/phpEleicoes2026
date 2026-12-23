<?php
// ------------------------------------------------------------
// listar_membros.php — Listagem, Ordenação, Inclusão/Edição (Modal) e Exclusão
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
// USUÁRIO LOGADO E PERMISSÕES
// ============================================================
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
$podeEditar     = ($__ehSuper || $__ehAdminNivel);
$podeExcluir    = ($__ehSuper || $__ehAdminNivel);

$__rotuloPerfil = function_exists('rotuloPerfil') ? rotuloPerfil($__perfil) : strtoupper($__perfil ?: 'VISITANTE');
$__classePerfil = $__ehSuper ? 'perfil-super' : ($__ehAdminNivel ? 'perfil-admin' : '');

// ============================================================
// DETECÇÃO DE TABELAS E COLUNAS
// ============================================================
$temTabEquipes     = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_equipes'")->fetchColumn();
$temTabMembros     = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_membros'")->fetchColumn();
$temTabMembroSecao = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_membro_secao'")->fetchColumn();

$colsMembros = [];
if ($temTabMembros) {
    foreach ($pdo->query("SHOW COLUMNS FROM lideranca_membros") as $c) {
        $colsMembros[] = $c['Field'];
    }
}
$temColEquipe = ($temTabEquipes && in_array('equipe_id', $colsMembros, true));
$colBairro    = in_array('comunidade_bairro', $colsMembros, true) ? 'comunidade_bairro'
              : (in_array('bairro', $colsMembros, true) ? 'bairro' : null);
$temColFuncao = in_array('funcao', $colsMembros, true);
$temColApel   = in_array('apelido', $colsMembros, true);
$temColMeta   = in_array('expectativa_votos', $colsMembros, true);
$temColAtivo  = in_array('ativo', $colsMembros, true);

$colLiderFk = in_array('lider_id', $colsMembros, true) ? 'lider_id'
            : (in_array('lideranca_id', $colsMembros, true) ? 'lideranca_id' : null);

// ============================================================
// AÇÕES POST: SALVAR (INCLUIR / EDITAR) E EXCLUIR
// ============================================================
$msgSucesso = '';
$msgErro    = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';

    // ---------- SALVAR (NOVO OU EDIÇÃO) ----------
    if ($acao === 'salvar_membro') {
        if (!$podeEditar) {
            $msgErro = 'Você não tem permissão para incluir ou editar membros.';
        } elseif (!$temTabMembros || $colLiderFk === null) {
            $msgErro = 'Estrutura da tabela lideranca_membros inválida.';
        } else {
            $membroId = (int)($_POST['membro_id'] ?? 0);
            $nome     = trim($_POST['nome'] ?? '');
            $liderId  = (int)($_POST['lider_id'] ?? 0);
            $equipeId = (int)($_POST['equipe_id'] ?? 0);
            $telefone = trim($_POST['telefone'] ?? '');
            $apelido  = trim($_POST['apelido'] ?? '');
            $bairro   = trim($_POST['bairro'] ?? '');
            $funcao   = trim($_POST['funcao'] ?? '');
            $meta     = (int)($_POST['expectativa_votos'] ?? 0);
            $ativo    = (int)($_POST['ativo'] ?? 1) === 1 ? 1 : 0;

            if ($nome === '') {
                $msgErro = 'O nome do membro é obrigatório.';
            } elseif ($liderId <= 0) {
                $msgErro = 'Selecione uma liderança para o membro.';
            } else {
                try {
                    $pdo->beginTransaction();

                    // Monta campos dinamicamente conforme o schema existente
                    $dados = [
                        'nome'      => $nome,
                        $colLiderFk => $liderId,
                        'telefone'  => $telefone !== '' ? $telefone : null,
                    ];
                    if ($temColEquipe) $dados['equipe_id'] = $equipeId > 0 ? $equipeId : null;
                    if ($temColApel)   $dados['apelido'] = $apelido !== '' ? $apelido : null;
                    if ($colBairro)    $dados[$colBairro] = $bairro !== '' ? $bairro : null;
                    if ($temColFuncao) $dados['funcao'] = $funcao !== '' ? $funcao : null;
                    if ($temColMeta)   $dados['expectativa_votos'] = max(0, $meta);
                    if ($temColAtivo)  $dados['ativo'] = $ativo;

                    if ($membroId > 0) {
                        // Se mudou de equipe, remove de responsável da equipe anterior
                        if ($temTabEquipes && $temColEquipe) {
                            $stmtOld = $pdo->prepare("SELECT equipe_id FROM lideranca_membros WHERE id = :id");
                            $stmtOld->execute([':id' => $membroId]);
                            $oldEquipeId = (int)$stmtOld->fetchColumn();
                            if ($oldEquipeId > 0 && $oldEquipeId !== $equipeId) {
                                $pdo->prepare("UPDATE lideranca_equipes SET responsavel_membro_id = NULL WHERE id = :eid AND responsavel_membro_id = :mid")
                                    ->execute([':eid' => $oldEquipeId, ':mid' => $membroId]);
                            }
                        }

                        $sets = [];
                        $pars = [':_id' => $membroId];
                        foreach ($dados as $col => $val) {
                            $sets[] = "`$col` = :$col";
                            $pars[":$col"] = $val;
                        }
                        $sqlUp = "UPDATE lideranca_membros SET " . implode(', ', $sets) . " WHERE id = :_id";
                        $stmtUp = $pdo->prepare($sqlUp);
                        $stmtUp->execute($pars);
                        $pdo->commit();
                        $msgSucesso = 'Membro #' . $membroId . ' atualizado com sucesso.';
                    } else {
                        $colsSql = [];
                        $valsSql = [];
                        $pars    = [];
                        foreach ($dados as $col => $val) {
                            $colsSql[] = "`$col`";
                            $valsSql[] = ":$col";
                            $pars[":$col"] = $val;
                        }
                        $sqlIn = "INSERT INTO lideranca_membros (" . implode(', ', $colsSql) . ") VALUES (" . implode(', ', $valsSql) . ")";
                        $stmtIn = $pdo->prepare($sqlIn);
                        $stmtIn->execute($pars);
                        $novoId = (int)$pdo->lastInsertId();
                        $pdo->commit();
                        $msgSucesso = 'Membro #' . $novoId . ' cadastrado com sucesso.';
                    }
                } catch (Exception $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $msgErro = 'Erro ao salvar membro: ' . $e->getMessage();
                }
            }
        }
    }

    // ---------- EXCLUIR ----------
    if ($acao === 'excluir') {
        if (!$podeExcluir) {
            $msgErro = 'Você não tem permissão para excluir membros.';
        } elseif (!$temTabMembros) {
            $msgErro = 'A tabela lideranca_membros não existe neste banco.';
        } else {
            $idExcluir = (int)($_POST['membro_id'] ?? 0);
            if ($idExcluir > 0) {
                try {
                    $pdo->beginTransaction();

                    if ($temTabEquipes) {
                        $pdo->prepare("UPDATE lideranca_equipes SET responsavel_membro_id = NULL WHERE responsavel_membro_id = :id")
                            ->execute([':id' => $idExcluir]);
                    }
                    if ($temTabMembroSecao) {
                        $pdo->prepare("DELETE FROM lideranca_membro_secao WHERE membro_id = :id")
                            ->execute([':id' => $idExcluir]);
                    }

                    $stmtDel = $pdo->prepare("DELETE FROM lideranca_membros WHERE id = :id");
                    $stmtDel->execute([':id' => $idExcluir]);

                    if ($stmtDel->rowCount() > 0) {
                        $pdo->commit();
                        $msgSucesso = 'Membro #' . $idExcluir . ' excluído com sucesso.';
                    } else {
                        $pdo->rollBack();
                        $msgErro = 'Membro não encontrado ou já foi excluído.';
                    }
                } catch (Exception $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $msgErro = 'Erro ao excluir membro: ' . $e->getMessage();
                }
            } else {
                $msgErro = 'ID de membro inválido.';
            }
        }
    }
}

// ============================================================
// FILTROS E ORDENAÇÃO GET
// ============================================================
$filtroCoord  = (int)($_GET['coordenador'] ?? 0);
$filtroLider  = (int)($_GET['lider'] ?? 0);
$filtroEquipe = (int)($_GET['equipe'] ?? 0);
$filtroStatus = $_GET['status'] ?? 'todos';
$filtroBusca  = trim($_GET['busca'] ?? '');

$mapaOrdenacao = [
    'id'          => 'm.id',
    'nome'        => 'm.nome',
    'coordenador' => 'c.nome',
    'lideranca'   => 'l.nome',
    'telefone'    => 'm.telefone',
];
if ($temColEquipe) $mapaOrdenacao['equipe'] = 'e.nome';
if ($colBairro)    $mapaOrdenacao['bairro'] = "m.`$colBairro`";
if ($temColMeta)   $mapaOrdenacao['meta']   = 'COALESCE(m.expectativa_votos, 0)';
if ($temColAtivo)  $mapaOrdenacao['status'] = 'COALESCE(m.ativo, 1)';

$ordem = $_GET['ordem'] ?? '';
$dir   = strtoupper($_GET['dir'] ?? 'ASC');
if ($dir !== 'ASC' && $dir !== 'DESC') $dir = 'ASC';

if (isset($mapaOrdenacao[$ordem])) {
    $orderBySql = $mapaOrdenacao[$ordem] . ' ' . $dir . ', m.nome ASC';
} else {
    $ordem = '';
    $orderBySql = 'c.nome ASC, l.nome ASC, m.nome ASC';
}

function linkOrdem(string $coluna, string $rotulo, string $ordemAtual, string $dirAtual): string {
    $params = $_GET;
    $params['ordem'] = $coluna;
    $params['dir']   = ($ordemAtual === $coluna && $dirAtual === 'ASC') ? 'DESC' : 'ASC';
    $url = 'listar_membros.php?' . http_build_query($params);

    if ($ordemAtual === $coluna) {
        $icone = ($dirAtual === 'ASC') ? ' ▲' : ' ▼';
        $cls   = 'th-sort ativo';
    } else {
        $icone = ' ⇅';
        $cls   = 'th-sort';
    }
    return '<a href="' . htmlspecialchars($url) . '" class="' . $cls . '">' . htmlspecialchars($rotulo) . '<span class="sort-ico">' . $icone . '</span></a>';
}

// ============================================================
// LISTAS PARA OS SELECTS (FILTROS E MODAL)
// ============================================================
$listaCoords = $pdo->query("SELECT id, nome FROM coordenadores ORDER BY nome")->fetchAll();

$todasLiderancasModal = $pdo->query("
    SELECT l.id, l.nome, l.coordenador_id, c.nome AS coord_nome
      FROM liderancas l
      LEFT JOIN coordenadores c ON c.id = l.coordenador_id
     ORDER BY c.nome ASC, l.nome ASC
")->fetchAll();

$todasEquipesModal = [];
if ($temTabEquipes) {
    $todasEquipesModal = $pdo->query("
        SELECT id, nome, lider_id
          FROM lideranca_equipes
         ORDER BY nome ASC
    ")->fetchAll();
}

$sqlLider = "SELECT id, nome, coordenador_id FROM liderancas";
$parsLider = [];
if ($filtroCoord > 0) {
    $sqlLider .= " WHERE coordenador_id = :cid";
    $parsLider[':cid'] = $filtroCoord;
}
$sqlLider .= " ORDER BY nome";
$stmtL = $pdo->prepare($sqlLider);
$stmtL->execute($parsLider);
$listaLideres = $stmtL->fetchAll();

$listaEquipes = [];
if ($temTabEquipes) {
    $sqlEq = "SELECT id, nome, lider_id FROM lideranca_equipes";
    $parsEq = [];
    if ($filtroLider > 0) {
        $sqlEq .= " WHERE lider_id = :lid";
        $parsEq[':lid'] = $filtroLider;
    }
    $sqlEq .= " ORDER BY nome";
    $stmtE = $pdo->prepare($sqlEq);
    $stmtE->execute($parsEq);
    $listaEquipes = $stmtE->fetchAll();
}

// ============================================================
// CONSULTA PRINCIPAL DOS MEMBROS
// ============================================================
$membros   = [];
$totalMeta = 0;

if ($temTabMembros && $colLiderFk !== null) {
    $where  = [];
    $params = [];

    if ($filtroCoord > 0) {
        $where[] = "c.id = :cid";
        $params[':cid'] = $filtroCoord;
    }
    if ($filtroLider > 0) {
        $where[] = "l.id = :lid";
        $params[':lid'] = $filtroLider;
    }
    if ($filtroEquipe > 0 && $temColEquipe) {
        $where[] = "m.equipe_id = :eid";
        $params[':eid'] = $filtroEquipe;
    }
    if ($temColAtivo) {
        if ($filtroStatus === 'ativos')   $where[] = "m.ativo = 1";
        if ($filtroStatus === 'inativos') $where[] = "m.ativo = 0";
    }
    if ($filtroBusca !== '') {
        $likes = ["m.nome LIKE :busca", "m.telefone LIKE :busca", "l.nome LIKE :busca"];
        if ($temColApel) $likes[] = "m.apelido LIKE :busca";
        if ($colBairro)  $likes[] = "m.`$colBairro` LIKE :busca";
        $where[] = '(' . implode(' OR ', $likes) . ')';
        $params[':busca'] = '%' . $filtroBusca . '%';
    }

    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $selApel   = $temColApel   ? "m.apelido,"               : "NULL AS apelido,";
    $selBairro = $colBairro    ? "m.`$colBairro` AS bairro," : "NULL AS bairro,";
    $selFuncao = $temColFuncao ? "m.funcao,"                : "NULL AS funcao,";
    $selMeta   = $temColMeta   ? "COALESCE(m.expectativa_votos, 0) AS expectativa_votos," : "0 AS expectativa_votos,";
    $selAtivo  = $temColAtivo  ? "COALESCE(m.ativo, 1) AS ativo," : "1 AS ativo,";

    if ($temColEquipe) {
        $joinEquipe = "LEFT JOIN lideranca_equipes e ON e.id = m.equipe_id";
        $selEquipe  = "m.equipe_id, e.nome AS equipe_nome, (e.responsavel_membro_id = m.id) AS eh_responsavel,";
    } else {
        $joinEquipe = "";
        $selEquipe  = "NULL AS equipe_id, NULL AS equipe_nome, 0 AS eh_responsavel,";
    }

    $sql = "
        SELECT m.id, m.nome, m.telefone,
               m.`$colLiderFk` AS lider_id,
               $selApel
               $selBairro
               $selFuncao
               $selMeta
               $selAtivo
               $selEquipe
               l.nome AS lider_nome,
               c.nome AS coord_nome
          FROM lideranca_membros m
          LEFT JOIN liderancas l ON l.id = m.`$colLiderFk`
          LEFT JOIN coordenadores c ON c.id = l.coordenador_id
          $joinEquipe
          $whereSql
         ORDER BY $orderBySql
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $membros = $stmt->fetchAll();

    foreach ($membros as $mb) {
        $totalMeta += (int)$mb['expectativa_votos'];
    }
}

$qsAtual = http_build_query($_GET);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Listar Membros</title>
<style>
    * { box-sizing: border-box; }
    body { font-family: Arial, sans-serif; margin: 20px; background: #f5f7fa; color: #333; }
    .topo-nav {
        display: flex; justify-content: space-between; align-items: center;
        margin-bottom: 14px; flex-wrap: wrap; gap: 10px;
    }
    .topo-nav a { color: #0069d9; text-decoration: none; font-weight: bold; font-size: 14px; margin-right: 14px; }
    .topo-nav a:hover { text-decoration: underline; }

    .barra-usuario {
        background: #fff; padding: 10px 16px; border-radius: 6px;
        box-shadow: 0 1px 3px rgba(0,0,0,.08); display: flex; align-items: center;
        gap: 12px; flex-wrap: wrap; font-size: 13.5px; margin-bottom: 16px;
        border-left: 5px solid #6f42c1;
    }
    .perfil-tag {
        font-size: 10px; padding: 2px 8px; border-radius: 8px;
        font-weight: bold; background: #e6f0fa; color: #0069d9;
    }
    .perfil-tag.perfil-super { background: #dc3545; color: #fff; }
    .perfil-tag.perfil-admin { background: #fff3cd; color: #856404; }

    .titulo-linha {
        display: flex; justify-content: space-between; align-items: center;
        flex-wrap: wrap; gap: 12px; margin-bottom: 14px;
    }
    h1 { margin: 0; font-size: 22px; color: #1f2d3d; }

    .alerta {
        padding: 12px 16px; border-radius: 6px; margin-bottom: 16px; font-size: 13.5px; font-weight: bold;
    }
    .alerta-ok   { background: #d4f5dd; color: #1c7a34; border-left: 5px solid #28a745; }
    .alerta-erro { background: #fdecea; color: #a71d2a; border-left: 5px solid #dc3545; }

    .form-filtros {
        background: #fff; padding: 14px 18px; border-radius: 8px;
        box-shadow: 0 1px 4px rgba(0,0,0,.08); margin-bottom: 18px;
        display: flex; flex-wrap: wrap; align-items: flex-end; gap: 12px;
    }
    .filtro-item { display: flex; flex-direction: column; gap: 4px; }
    .filtro-item label { font-size: 11.5px; font-weight: bold; color: #555; text-transform: uppercase; }
    .filtro-item select, .filtro-item input[type="text"] {
        padding: 7px 10px; border: 1px solid #ccc; border-radius: 4px; font-size: 13px; background: #fff;
    }

    .btn {
        display: inline-block; padding: 7px 13px; border-radius: 4px; border: none;
        cursor: pointer; text-decoration: none; font-size: 13px; font-weight: bold;
    }
    .btn-primary { background: #0069d9; color: #fff; } .btn-primary:hover { background: #0053b3; }
    .btn-success { background: #28a745; color: #fff; } .btn-success:hover { background: #218838; }
    .btn-sec     { background: #6c757d; color: #fff; } .btn-sec:hover     { background: #5a6268; }
    .btn-edit    { background: #ffc107; color: #212529; padding: 4px 9px; font-size: 12px; }
    .btn-edit:hover { background: #e0a800; }
    .btn-del     { background: #dc3545; color: #fff; padding: 4px 9px; font-size: 12px; }
    .btn-del:hover  { background: #b02a37; }

    .resumo {
        display: flex; gap: 16px; flex-wrap: wrap; margin-bottom: 14px; font-size: 13.5px;
    }
    .resumo-card {
        background: #fff; padding: 10px 16px; border-radius: 6px;
        box-shadow: 0 1px 3px rgba(0,0,0,.08); border-left: 4px solid #6f42c1;
    }

    .tabela-wrap {
        background: #fff; border-radius: 8px; box-shadow: 0 1px 4px rgba(0,0,0,.08); overflow-x: auto;
    }
    table { border-collapse: collapse; width: 100%; font-size: 12.5px; }
    th, td { border: 1px solid #dee2e6; padding: 8px 10px; vertical-align: middle; }
    th { background: #6f42c1; color: #fff; text-align: left; }
    th a.th-sort {
        color: #fff; text-decoration: none; display: inline-flex;
        align-items: center; gap: 4px; width: 100%;
    }
    th a.th-sort:hover { text-decoration: underline; }
    th a.th-sort .sort-ico { opacity: .65; font-size: 11px; }
    th a.th-sort.ativo .sort-ico { opacity: 1; }
    th.num a.th-sort { justify-content: flex-end; }
    th.centro a.th-sort { justify-content: center; }

    tbody tr:nth-child(even) { background: #f9fbfd; }
    tbody tr:hover { background: #f3ecff; }
    .num { text-align: right; }
    .centro { text-align: center; }
    .acoes-cell { display: flex; gap: 5px; justify-content: center; flex-wrap: nowrap; }

    .badge { display: inline-block; padding: 2px 8px; border-radius: 12px; font-size: 11px; font-weight: bold; }
    .b-ativo   { background: #d4f5dd; color: #1c7a34; }
    .b-inativo { background: #e9ecef; color: #555; }
    .b-meta    { background: #fff0e0; color: #c25b00; }
    .vazio     { color: #999; font-style: italic; }

    /* Modal */
    .modal-overlay {
        position: fixed; inset: 0; background: rgba(0, 0, 0, .55);
        display: none; align-items: center; justify-content: center;
        z-index: 9999; padding: 16px;
    }
    .modal-overlay.aberto { display: flex; }
    .modal-box {
        background: #fff; border-radius: 10px; width: 100%; max-width: 620px;
        box-shadow: 0 10px 30px rgba(0,0,0,.25); overflow: hidden;
        animation: modalFade .18s ease-out;
    }
    @keyframes modalFade {
        from { transform: translateY(-10px); opacity: 0; }
        to   { transform: translateY(0); opacity: 1; }
    }
    .modal-head {
        background: #6f42c1; color: #fff; padding: 14px 18px;
        display: flex; justify-content: space-between; align-items: center;
    }
    .modal-head h2 { margin: 0; font-size: 17px; }
    .modal-close {
        background: transparent; border: none; color: #fff; font-size: 22px;
        cursor: pointer; line-height: 1; padding: 0 4px;
    }
    .modal-body {
        padding: 18px; display: grid; grid-template-columns: 1fr 1fr; gap: 12px 14px;
        max-height: 75vh; overflow-y: auto;
    }
    .modal-field { display: flex; flex-direction: column; gap: 4px; }
    .modal-field.full { grid-column: 1 / -1; }
    .modal-field label { font-size: 12px; font-weight: bold; color: #444; }
    .modal-field input, .modal-field select {
        padding: 8px 10px; border: 1px solid #ccc; border-radius: 5px; font-size: 13.5px; width: 100%;
    }
    .modal-foot {
        padding: 12px 18px; background: #f8f9fa; border-top: 1px solid #e9ecef;
        display: flex; justify-content: flex-end; gap: 8px;
    }
    @media (max-width: 560px) {
        .modal-body { grid-template-columns: 1fr; }
    }
</style>
</head>
<body>

<div class="topo-nav">
    <div>
        <a href="index_card.php">&larr; Menu Principal</a>
        <a href="listar_equipes.php">🧩 Listar Equipes</a>
        <a href="relatorio_desempenho.php">📊 Relatório de Desempenho</a>
    </div>
</div>

<div class="barra-usuario">
    <span>👤 Olá, <strong><?= htmlspecialchars($__u['nome'] ?? '—') ?></strong></span>
    <span class="perfil-tag <?= htmlspecialchars($__classePerfil) ?>"><?= htmlspecialchars($__rotuloPerfil) ?></span>
    <?php if (!$podeEditar): ?>
        <span style="font-size:12px; color:#777;">(Modo leitura — inclusão, edição e exclusão restritas a admin)</span>
    <?php endif; ?>
</div>

<div class="titulo-linha">
    <h1>👥 Lista de Membros</h1>
    <?php if ($podeEditar): ?>
        <button type="button" class="btn btn-success" onclick="abrirModalNovo()">➕ Novo Membro</button>
    <?php endif; ?>
</div>

<?php if ($msgSucesso): ?>
    <div class="alerta alerta-ok">✅ <?= htmlspecialchars($msgSucesso) ?></div>
<?php endif; ?>
<?php if ($msgErro): ?>
    <div class="alerta alerta-erro">⚠️ <?= htmlspecialchars($msgErro) ?></div>
<?php endif; ?>

<form method="get" action="listar_membros.php" class="form-filtros">
    <?php if ($ordem !== ''): ?>
        <input type="hidden" name="ordem" value="<?= htmlspecialchars($ordem) ?>">
        <input type="hidden" name="dir" value="<?= htmlspecialchars($dir) ?>">
    <?php endif; ?>

    <div class="filtro-item">
        <label for="coordenador">Coordenador</label>
        <select name="coordenador" id="coordenador" onchange="this.form.lider.value='0'; this.form.submit();">
            <option value="0">— Todos —</option>
            <?php foreach ($listaCoords as $co): ?>
                <option value="<?= (int)$co['id'] ?>" <?= ((int)$co['id'] === $filtroCoord) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($co['nome']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="filtro-item">
        <label for="lider">Liderança</label>
        <select name="lider" id="lider" onchange="this.form.submit();">
            <option value="0">— Todas —</option>
            <?php foreach ($listaLideres as $li): ?>
                <option value="<?= (int)$li['id'] ?>" <?= ((int)$li['id'] === $filtroLider) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($li['nome']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <?php if ($temColEquipe): ?>
    <div class="filtro-item">
        <label for="equipe">Equipe</label>
        <select name="equipe" id="equipe">
            <option value="0">— Todas —</option>
            <?php foreach ($listaEquipes as $eq): ?>
                <option value="<?= (int)$eq['id'] ?>" <?= ((int)$eq['id'] === $filtroEquipe) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($eq['nome']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php endif; ?>

    <div class="filtro-item">
        <label for="status">Status</label>
        <select name="status" id="status">
            <option value="todos"    <?= $filtroStatus === 'todos'    ? 'selected' : '' ?>>Todos</option>
            <option value="ativos"   <?= $filtroStatus === 'ativos'   ? 'selected' : '' ?>>Ativos</option>
            <option value="inativos" <?= $filtroStatus === 'inativos' ? 'selected' : '' ?>>Inativos</option>
        </select>
    </div>

    <div class="filtro-item">
        <label for="busca">Buscar</label>
        <input type="text" name="busca" id="busca" value="<?= htmlspecialchars($filtroBusca) ?>" placeholder="Nome, telefone, bairro..." style="min-width:200px;">
    </div>

    <div>
        <button type="submit" class="btn btn-primary">🔎 Filtrar</button>
        <a href="listar_membros.php" class="btn btn-sec">Limpar</a>
    </div>
</form>

<div class="resumo">
    <div class="resumo-card">Total encontrado: <strong><?= number_format(count($membros), 0, ',', '.') ?></strong> membro(s)</div>
    <div class="resumo-card" style="border-left-color:#fd7e14;">Meta somada: <strong><?= number_format($totalMeta, 0, ',', '.') ?></strong> votos</div>
</div>

<div class="tabela-wrap">
    <table>
        <thead>
            <tr>
                <th style="width:65px;" class="centro"><?= linkOrdem('id', 'ID', $ordem, $dir) ?></th>
                <th><?= linkOrdem('nome', 'Membro', $ordem, $dir) ?></th>
                <th><?= linkOrdem('coordenador', 'Coordenador', $ordem, $dir) ?></th>
                <th><?= linkOrdem('lideranca', 'Liderança', $ordem, $dir) ?></th>
                <?php if ($temColEquipe): ?>
                    <th><?= linkOrdem('equipe', 'Equipe', $ordem, $dir) ?></th>
                <?php endif; ?>
                <th><?= $colBairro ? linkOrdem('bairro', 'Bairro / Comunidade', $ordem, $dir) : 'Bairro / Comunidade' ?></th>
                <th style="width:130px;"><?= linkOrdem('telefone', 'Telefone', $ordem, $dir) ?></th>
                <th class="num" style="width:90px;"><?= $temColMeta ? linkOrdem('meta', 'Meta', $ordem, $dir) : 'Meta' ?></th>
                <th class="centro" style="width:90px;"><?= $temColAtivo ? linkOrdem('status', 'Status', $ordem, $dir) : 'Status' ?></th>
                <?php if ($podeEditar || $podeExcluir): ?>
                    <th class="centro" style="width:155px;">Ações</th>
                <?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php if (!$membros): ?>
                <tr>
                    <td colspan="10" class="centro vazio" style="padding:20px;">
                        Nenhum membro encontrado com os filtros selecionados.
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($membros as $mb):
                    $nomeExib = $mb['nome'] . (!empty($mb['apelido']) ? ' (' . $mb['apelido'] . ')' : '');
                    $jsonMb = htmlspecialchars(json_encode([
                        'id'                => (int)$mb['id'],
                        'nome'              => (string)$mb['nome'],
                        'apelido'           => (string)($mb['apelido'] ?? ''),
                        'lider_id'          => (int)($mb['lider_id'] ?? 0),
                        'equipe_id'         => (int)($mb['equipe_id'] ?? 0),
                        'telefone'          => (string)($mb['telefone'] ?? ''),
                        'bairro'            => (string)($mb['bairro'] ?? ''),
                        'funcao'            => (string)($mb['funcao'] ?? ''),
                        'expectativa_votos' => (int)($mb['expectativa_votos'] ?? 0),
                        'ativo'             => (int)($mb['ativo'] ?? 1),
                    ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                ?>
                <tr>
                    <td class="centro">#<?= (int)$mb['id'] ?></td>
                    <td>
                        <?= !empty($mb['eh_responsavel']) ? '⭐ ' : '' ?>
                        <strong><?= htmlspecialchars($mb['nome']) ?></strong>
                        <?php if (!empty($mb['apelido'])): ?>
                            <span style="color:#666; font-size:11.5px;">(<?= htmlspecialchars($mb['apelido']) ?>)</span>
                        <?php endif; ?>
                        <?php if (!empty($mb['funcao'])): ?>
                            <div style="font-size:11px; color:#666;"><?= htmlspecialchars($mb['funcao']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><?= !empty($mb['coord_nome']) ? htmlspecialchars($mb['coord_nome']) : '<span class="vazio">—</span>' ?></td>
                    <td><?= !empty($mb['lider_nome']) ? htmlspecialchars($mb['lider_nome']) : '<span class="vazio">—</span>' ?></td>
                    <?php if ($temColEquipe): ?>
                        <td><?= !empty($mb['equipe_nome']) ? htmlspecialchars($mb['equipe_nome']) : '<span class="vazio">Sem equipe</span>' ?></td>
                    <?php endif; ?>
                    <td><?= !empty($mb['bairro']) ? htmlspecialchars($mb['bairro']) : '<span class="vazio">—</span>' ?></td>
                    <td><?= !empty($mb['telefone']) ? htmlspecialchars($mb['telefone']) : '<span class="vazio">—</span>' ?></td>
                    <td class="num">
                        <?= (int)$mb['expectativa_votos'] > 0
                            ? '<span class="badge b-meta">' . number_format((int)$mb['expectativa_votos'], 0, ',', '.') . '</span>'
                            : '<span class="vazio">—</span>' ?>
                    </td>
                    <td class="centro">
                        <?= (int)$mb['ativo'] === 1
                            ? '<span class="badge b-ativo">Ativo</span>'
                            : '<span class="badge b-inativo">Inativo</span>' ?>
                    </td>
                    <?php if ($podeEditar || $podeExcluir): ?>
                        <td class="centro">
                            <div class="acoes-cell">
                                <?php if ($podeEditar): ?>
                                    <button type="button" class="btn btn-edit" onclick='abrirModalEditar(<?= $jsonMb ?>)'>✏️ Editar</button>
                                <?php endif; ?>
                                <?php if ($podeExcluir): ?>
                                    <form method="post"
                                          action="listar_membros.php<?= $qsAtual ? '?' . htmlspecialchars($qsAtual) : '' ?>"
                                          style="display:inline;"
                                          onsubmit="return confirm('Confirma a exclusão do membro <?= htmlspecialchars(addslashes($nomeExib)) ?>?\n\nEsta ação não pode ser desfeita.');">
                                        <input type="hidden" name="acao" value="excluir">
                                        <input type="hidden" name="membro_id" value="<?= (int)$mb['id'] ?>">
                                        <button type="submit" class="btn btn-del">🗑 Excluir</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<!-- ============================================================
     MODAL: NOVO / EDITAR MEMBRO
     ============================================================ -->
<?php if ($podeEditar): ?>
<div class="modal-overlay" id="modalMembro" aria-hidden="true">
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="modalTitulo">
        <div class="modal-head">
            <h2 id="modalTitulo">➕ Novo Membro</h2>
            <button type="button" class="modal-close" onclick="fecharModalMembro()" aria-label="Fechar">&times;</button>
        </div>

        <form method="post" action="listar_membros.php<?= $qsAtual ? '?' . htmlspecialchars($qsAtual) : '' ?>" id="formMembro">
            <input type="hidden" name="acao" value="salvar_membro">
            <input type="hidden" name="membro_id" id="m_id" value="0">

            <div class="modal-body">
                <div class="modal-field full">
                    <label for="m_nome">Nome completo *</label>
                    <input type="text" name="nome" id="m_nome" required maxlength="150" placeholder="Digite o nome do membro">
                </div>

                <?php if ($temColApel): ?>
                <div class="modal-field">
                    <label for="m_apelido">Apelido</label>
                    <input type="text" name="apelido" id="m_apelido" maxlength="100" placeholder="Como é conhecido">
                </div>
                <?php endif; ?>

                <div class="modal-field <?= $temColApel ? '' : 'full' ?>">
                    <label for="m_telefone">Telefone / WhatsApp</label>
                    <input type="text" name="telefone" id="m_telefone" maxlength="30" placeholder="(81) 99999-9999">
                </div>

                <div class="modal-field <?= $temColEquipe ? '' : 'full' ?>">
                    <label for="m_lider_id">Liderança *</label>
                    <select name="lider_id" id="m_lider_id" required onchange="filtrarEquipesModal(this.value, 0)">
                        <option value="">— Selecione a liderança —</option>
                        <?php foreach ($todasLiderancasModal as $lm): ?>
                            <option value="<?= (int)$lm['id'] ?>">
                                <?= htmlspecialchars($lm['nome']) ?>
                                <?= !empty($lm['coord_nome']) ? ' (' . htmlspecialchars($lm['coord_nome']) . ')' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <?php if ($temColEquipe): ?>
                <div class="modal-field">
                    <label for="m_equipe_id">Equipe</label>
                    <select name="equipe_id" id="m_equipe_id">
                        <option value="0">— Sem equipe —</option>
                    </select>
                </div>
                <?php endif; ?>

                <?php if ($colBairro): ?>
                <div class="modal-field">
                    <label for="m_bairro">Bairro / Comunidade</label>
                    <input type="text" name="bairro" id="m_bairro" maxlength="150" placeholder="Ex: Boa Viagem">
                </div>
                <?php endif; ?>

                <?php if ($temColFuncao): ?>
                <div class="modal-field">
                    <label for="m_funcao">Função / Papel</label>
                    <input type="text" name="funcao" id="m_funcao" maxlength="100" placeholder="Ex: Apoio, Fiscal, Coordenador de Rua">
                </div>
                <?php endif; ?>

                <?php if ($temColMeta): ?>
                <div class="modal-field">
                    <label for="m_meta">Meta (Expectativa de votos)</label>
                    <input type="number" name="expectativa_votos" id="m_meta" min="0" step="1" value="0">
                </div>
                <?php endif; ?>

                <?php if ($temColAtivo): ?>
                <div class="modal-field">
                    <label for="m_ativo">Status</label>
                    <select name="ativo" id="m_ativo">
                        <option value="1">Ativo</option>
                        <option value="0">Inativo</option>
                    </select>
                </div>
                <?php endif; ?>
            </div>

            <div class="modal-foot">
                <button type="button" class="btn btn-sec" onclick="fecharModalMembro()">Cancelar</button>
                <button type="submit" class="btn btn-success">💾 Salvar Membro</button>
            </div>
        </form>
    </div>
</div>

<script>
const TODAS_EQUIPES = <?= json_encode($todasEquipesModal, JSON_UNESCAPED_UNICODE) ?>;
const MODAL = document.getElementById('modalMembro');

function filtrarEquipesModal(liderId, equipeSelecionada) {
    const selEq = document.getElementById('m_equipe_id');
    if (!selEq) return;

    selEq.innerHTML = '<option value="0">— Sem equipe —</option>';
    const lidNum = parseInt(liderId || 0, 10);

    TODAS_EQUIPES.forEach(eq => {
        if (lidNum > 0 && parseInt(eq.lider_id, 10) !== lidNum) return;
        const opt = document.createElement('option');
        opt.value = eq.id;
        opt.textContent = eq.nome;
        if (parseInt(eq.id, 10) === parseInt(equipeSelecionada || 0, 10)) {
            opt.selected = true;
        }
        selEq.appendChild(opt);
    });
}

function abrirModalNovo() {
    document.getElementById('modalTitulo').textContent = '➕ Novo Membro';
    document.getElementById('m_id').value = '0';
    document.getElementById('m_nome').value = '';
    document.getElementById('m_telefone').value = '';
    if (document.getElementById('m_apelido')) document.getElementById('m_apelido').value = '';
    if (document.getElementById('m_bairro'))  document.getElementById('m_bairro').value = '';
    if (document.getElementById('m_funcao'))  document.getElementById('m_funcao').value = '';
    if (document.getElementById('m_meta'))    document.getElementById('m_meta').value = '0';
    if (document.getElementById('m_ativo'))   document.getElementById('m_ativo').value = '1';

    const lidFiltro = <?= (int)$filtroLider ?>;
    const eqFiltro  = <?= (int)$filtroEquipe ?>;
    document.getElementById('m_lider_id').value = lidFiltro > 0 ? String(lidFiltro) : '';
    filtrarEquipesModal(lidFiltro, eqFiltro);

    MODAL.classList.add('aberto');
    MODAL.setAttribute('aria-hidden', 'false');
    setTimeout(() => document.getElementById('m_nome').focus(), 50);
}

function abrirModalEditar(mb) {
    document.getElementById('modalTitulo').textContent = '✏️ Editar Membro #' + mb.id;
    document.getElementById('m_id').value = mb.id;
    document.getElementById('m_nome').value = mb.nome || '';
    document.getElementById('m_telefone').value = mb.telefone || '';
    if (document.getElementById('m_apelido')) document.getElementById('m_apelido').value = mb.apelido || '';
    if (document.getElementById('m_bairro'))  document.getElementById('m_bairro').value = mb.bairro || '';
    if (document.getElementById('m_funcao'))  document.getElementById('m_funcao').value = mb.funcao || '';
    if (document.getElementById('m_meta'))    document.getElementById('m_meta').value = mb.expectativa_votos || 0;
    if (document.getElementById('m_ativo'))   document.getElementById('m_ativo').value = String(mb.ativo);

    document.getElementById('m_lider_id').value = mb.lider_id > 0 ? String(mb.lider_id) : '';
    filtrarEquipesModal(mb.lider_id, mb.equipe_id);

    MODAL.classList.add('aberto');
    MODAL.setAttribute('aria-hidden', 'false');
    setTimeout(() => document.getElementById('m_nome').focus(), 50);
}

function fecharModalMembro() {
    MODAL.classList.remove('aberto');
    MODAL.setAttribute('aria-hidden', 'true');
}

MODAL.addEventListener('click', function (e) {
    if (e.target === MODAL) fecharModalMembro();
});
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && MODAL.classList.contains('aberto')) {
        fecharModalMembro();
    }
});
</script>
<?php endif; ?>

</body>
</html>