<?php
// ------------------------------------------------------------
// organograma_drag.php
// Gestão visual Drag & Drop (Layout Modernizado):
//   - Botões "Novo Coordenador" e "Nova Liderança" (via modal)
//   - Lideranças = blocos quadrados
//   - Equipes    = blocos redondos (clique para ver/gerenciar membros)
//   - Botão "Coord." / "Associar Coord." em cada liderança (modal)
//   - No modal da equipe: renomear equipe, escolher liderança para todos, excluir equipe
//   - Botão Excluir em Coordenadores (solta as lideranças antes)
//   - Botão Excluir em Lideranças (solta as equipes antes)
//   - Botão Remover em Lideranças e Equipes
//   - Correção contra duplicação de membros em equipes sem liderança
//   - Arrastar Liderança -> Coordenador
//   - Arrastar Equipe    -> Liderança (leva os membros junto)
//   - Mover Membro       -> Equipe ou "Sem equipe" (via modal)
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
// USUÁRIO LOGADO / PERMISSÃO
// ============================================================
$__u = usuarioLogado();
$__perfil  = $__u['perfil'] ?? 'consulta';
$__ehAdmin = ($__perfil === 'superadmin' || $__perfil === 'admin');

// Checagem da estrutura de equipes
$temTabEquipes = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_equipes'")->fetchColumn();
$temColEquipe  = false;
if ($temTabEquipes) {
    foreach ($pdo->query("SHOW COLUMNS FROM lideranca_membros") as $c) {
        if ($c['Field'] === 'equipe_id') { $temColEquipe = true; break; }
    }
}

// ============================================================
// ENDPOINTS AJAX (DRAG & DROP + CRUD + REMOÇÃO + EXCLUSÃO)
// ============================================================
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!$__ehAdmin) throw new Exception('Sem permissão para alterar registros.');
        if (!$temTabEquipes || !$temColEquipe) {
            throw new Exception('Tabela lideranca_equipes ou coluna equipe_id não existe.');
        }

        $acao = $_GET['ajax'];

        // 0a. CRIAR NOVO COORDENADOR
        if ($acao === 'criar_coordenador') {
            $nome   = trim($_POST['nome'] ?? '');
            $numero = (int)($_POST['numero_candidato'] ?? 0);
            $ano    = (int)($_POST['ano_campanha'] ?? date('Y'));
            if ($nome === '') throw new Exception('Informe o nome do coordenador.');

            // Busca o nome do candidato se o número já existir na tabela coordenadores
            $nomeCand = null;
            if ($numero > 0) {
                $stCand = $pdo->prepare("SELECT nomeCandidatoResp FROM coordenadores WHERE numero_candidato = :num AND nomeCandidatoResp IS NOT NULL AND nomeCandidatoResp <> '' LIMIT 1");
                $stCand->execute([':num' => $numero]);
                $nomeCand = $stCand->fetchColumn() ?: null;
            }

            $st = $pdo->prepare("
                INSERT INTO coordenadores (nome, numero_candidato, nomeCandidatoResp, ano_campanha, ativo)
                VALUES (:nome, :num, :nome_cand, :ano, 1)
            ");
            $st->execute([
                ':nome'      => $nome,
                ':num'       => $numero,
                ':nome_cand' => $nomeCand,
                ':ano'       => $ano,
            ]);

            echo json_encode(['ok' => true, 'msg' => 'Coordenador "' . $nome . '" criado com sucesso.']);
            exit;
        }

        // 0b. CRIAR NOVA LIDERANÇA
        if ($acao === 'criar_lideranca') {
            $nome    = trim($_POST['nome'] ?? '');
            $coordId = (int)($_POST['coordenador_id'] ?? 0);
            if ($nome === '') throw new Exception('Informe o nome da liderança.');

            $st = $pdo->prepare("
                INSERT INTO liderancas (coordenador_id, nome, ativo)
                VALUES (:cid, :nome, 1)
            ");
            $st->execute([
                ':cid'  => $coordId > 0 ? $coordId : null,
                ':nome' => $nome,
            ]);

            echo json_encode(['ok' => true, 'msg' => 'Liderança "' . $nome . '" criada com sucesso.']);
            exit;
        }

        // 1. MOVER LIDERANÇA -> COORDENADOR
        if ($acao === 'mover_lideranca') {
            $liderId     = (int)($_POST['lider_id'] ?? 0);
            $novoCoordId = (int)($_POST['coordenador_id'] ?? 0);
            if ($liderId <= 0 || $novoCoordId <= 0) throw new Exception('Dados inválidos.');

            $stOld = $pdo->prepare("SELECT coordenador_id FROM liderancas WHERE id = :id");
            $stOld->execute([':id' => $liderId]);
            $rowOld = $stOld->fetch();
            if (!$rowOld) throw new Exception('Liderança não encontrada.');

            $coordAntigo = (int)($rowOld['coordenador_id'] ?? 0);
            if ($coordAntigo === $novoCoordId) {
                echo json_encode(['ok' => true, 'msg' => 'Sem alterações.']);
                exit;
            }

            $pdo->beginTransaction();
            $pdo->prepare("UPDATE liderancas SET coordenador_id = :cid WHERE id = :lid")
                ->execute([':cid' => $novoCoordId, ':lid' => $liderId]);

            if ($coordAntigo > 0) {
                $pdo->prepare("DELETE FROM lider_secao WHERE lider_id = :lid")
                    ->execute([':lid' => $liderId]);
            }

            $pdo->commit();
            echo json_encode(['ok' => true, 'msg' => 'Liderança vinculada ao coordenador.']);
            exit;
        }

        // 1b. REMOVER LIDERANÇA DO COORDENADOR (coordenador_id = NULL)
        if ($acao === 'remover_lideranca_coord') {
            $liderId = (int)($_POST['lider_id'] ?? 0);
            if ($liderId <= 0) throw new Exception('Liderança inválida.');

            $pdo->beginTransaction();
            $pdo->prepare("UPDATE liderancas SET coordenador_id = NULL WHERE id = :lid")
                ->execute([':lid' => $liderId]);
            $pdo->prepare("DELETE FROM lider_secao WHERE lider_id = :lid")
                ->execute([':lid' => $liderId]);
            $pdo->commit();

            echo json_encode(['ok' => true, 'msg' => 'Liderança removida do coordenador.']);
            exit;
        }

        // 1c. EXCLUIR COORDENADOR (solta as lideranças antes para não violar FK)
        if ($acao === 'excluir_coordenador') {
            $coordId = (int)($_POST['coordenador_id'] ?? 0);
            if ($coordId <= 0) throw new Exception('Coordenador inválido.');

            $pdo->beginTransaction();
            $pdo->prepare("UPDATE liderancas SET coordenador_id = NULL WHERE coordenador_id = :cid")
                ->execute([':cid' => $coordId]);
            $pdo->prepare("DELETE FROM coordenadores WHERE id = :cid")
                ->execute([':cid' => $coordId]);
            $pdo->commit();

            echo json_encode(['ok' => true, 'msg' => 'Coordenador excluído. As lideranças ficaram sem coordenador.']);
            exit;
        }

        // 1d. EXCLUIR LIDERANÇA (solta as equipes antes para não violar FK)
        if ($acao === 'excluir_lideranca') {
            $liderId = (int)($_POST['lider_id'] ?? 0);
            if ($liderId <= 0) throw new Exception('Liderança inválida.');

            $pdo->beginTransaction();

            // Desvincula as equipes (elas vão para "Equipes sem liderança" com seus membros)
            $pdo->prepare("UPDATE lideranca_equipes SET lider_id = NULL WHERE lider_id = :lid")
                ->execute([':lid' => $liderId]);

            // Remove vínculos de seções da liderança
            $pdo->prepare("DELETE FROM lider_secao WHERE lider_id = :lid")
                ->execute([':lid' => $liderId]);

            // Exclui a liderança
            $pdo->prepare("DELETE FROM liderancas WHERE id = :lid")
                ->execute([':lid' => $liderId]);

            $pdo->commit();
            echo json_encode(['ok' => true, 'msg' => 'Liderança excluída. As equipes ficaram sem liderança.']);
            exit;
        }

        // 2. MOVER EQUIPE -> LIDERANÇA (leva todos os membros junto)
        if ($acao === 'mover_equipe') {
            $equipeId    = (int)($_POST['equipe_id'] ?? 0);
            $novoLiderId = (int)($_POST['lider_id'] ?? 0);
            if ($equipeId <= 0 || $novoLiderId <= 0) throw new Exception('Dados inválidos.');

            $stEq = $pdo->prepare("SELECT lider_id, nome FROM lideranca_equipes WHERE id = :id");
            $stEq->execute([':id' => $equipeId]);
            $eq = $stEq->fetch();
            if (!$eq) throw new Exception('Equipe não encontrada.');
            if ((int)($eq['lider_id'] ?? 0) === $novoLiderId) {
                echo json_encode(['ok' => true, 'msg' => 'Sem alterações.']);
                exit;
            }

            $pdo->beginTransaction();
            $pdo->prepare("UPDATE lideranca_equipes SET lider_id = :lid WHERE id = :eid")
                ->execute([':lid' => $novoLiderId, ':eid' => $equipeId]);

            $stM = $pdo->prepare("UPDATE lideranca_membros SET lider_id = :lid WHERE equipe_id = :eid");
            $stM->execute([':lid' => $novoLiderId, ':eid' => $equipeId]);
            $movidos = $stM->rowCount();

            $pdo->commit();
            echo json_encode(['ok' => true, 'msg' => "Equipe movida junto com $movidos membro(s)."]);
            exit;
        }

        // 2b. REMOVER EQUIPE DA LIDERANÇA (lider_id = NULL)
        if ($acao === 'remover_equipe_lider') {
            $equipeId = (int)($_POST['equipe_id'] ?? 0);
            if ($equipeId <= 0) throw new Exception('Equipe inválida.');

            $pdo->prepare("UPDATE lideranca_equipes SET lider_id = NULL WHERE id = :eid")
                ->execute([':eid' => $equipeId]);

            echo json_encode(['ok' => true, 'msg' => 'Equipe removida da liderança.']);
            exit;
        }

        // 2c. EXCLUIR EQUIPE (solta os membros antes para não violar FK)
        if ($acao === 'excluir_equipe') {
            $equipeId = (int)($_POST['equipe_id'] ?? 0);
            if ($equipeId <= 0) throw new Exception('Equipe inválida.');

            $pdo->beginTransaction();

            // Desvincula os membros (eles ficam em "Sem equipe" da liderança)
            $pdo->prepare("UPDATE lideranca_membros SET equipe_id = NULL WHERE equipe_id = :eid")
                ->execute([':eid' => $equipeId]);

            // Exclui a equipe
            $pdo->prepare("DELETE FROM lideranca_equipes WHERE id = :eid")
                ->execute([':eid' => $equipeId]);

            $pdo->commit();
            echo json_encode(['ok' => true, 'msg' => 'Equipe excluída. Os membros ficaram em "Sem equipe".']);
            exit;
        }

        // 2d. RENOMEAR EQUIPE
        if ($acao === 'renomear_equipe') {
            $equipeId = (int)($_POST['equipe_id'] ?? 0);
            $novoNome = trim($_POST['nome'] ?? '');
            if ($equipeId <= 0) throw new Exception('Equipe inválida.');
            if ($novoNome === '') throw new Exception('Informe um nome válido para a equipe.');

            $st = $pdo->prepare("UPDATE lideranca_equipes SET nome = :nome WHERE id = :eid");
            $st->execute([':nome' => $novoNome, ':eid' => $equipeId]);

            echo json_encode(['ok' => true, 'msg' => 'Equipe renomeada com sucesso.']);
            exit;
        }

        // 3. MOVER MEMBRO -> EQUIPE (ou Sem equipe de uma Liderança)
        if ($acao === 'mover_membro') {
            $membroId    = (int)($_POST['membro_id'] ?? 0);
            $novaEquipe  = (int)($_POST['equipe_id'] ?? 0);
            $novoLiderId = (int)($_POST['lider_id'] ?? 0);
            if ($membroId <= 0) throw new Exception('Membro inválido.');

            $stM = $pdo->prepare("SELECT lider_id, equipe_id FROM lideranca_membros WHERE id = :id");
            $stM->execute([':id' => $membroId]);
            $mAtual = $stM->fetch();
            if (!$mAtual) throw new Exception('Membro não encontrado.');

            $equipeAntiga = (int)($mAtual['equipe_id'] ?? 0);

            if ($novaEquipe > 0) {
                $stEq = $pdo->prepare("SELECT lider_id FROM lideranca_equipes WHERE id = :id");
                $stEq->execute([':id' => $novaEquipe]);
                $liderDaEquipe = (int)$stEq->fetchColumn();
                $novoLiderId = ($liderDaEquipe > 0) ? $liderDaEquipe : (int)$mAtual['lider_id'];
            } elseif ($novoLiderId <= 0) {
                $novoLiderId = (int)$mAtual['lider_id'];
            }

            if ($equipeAntiga === $novaEquipe && (int)$mAtual['lider_id'] === $novoLiderId) {
                echo json_encode(['ok' => true, 'msg' => 'Sem alterações.']);
                exit;
            }

            $pdo->beginTransaction();

            if ($equipeAntiga > 0 && $equipeAntiga !== $novaEquipe) {
                $pdo->prepare("
                    UPDATE lideranca_equipes
                       SET responsavel_membro_id = NULL
                     WHERE id = :eid AND responsavel_membro_id = :mid
                ")->execute([':eid' => $equipeAntiga, ':mid' => $membroId]);
            }

            $pdo->prepare("
                UPDATE lideranca_membros
                   SET lider_id = :lid,
                       equipe_id = :eid
                 WHERE id = :mid
            ")->execute([
                ':lid' => $novoLiderId,
                ':eid' => $novaEquipe > 0 ? $novaEquipe : null,
                ':mid' => $membroId,
            ]);

            $pdo->commit();
            echo json_encode(['ok' => true, 'msg' => $novaEquipe > 0 ? 'Membro movido para a equipe.' : 'Membro movido para Sem equipe.']);
            exit;
        }

        throw new Exception('Ação desconhecida.');
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(400);
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
        exit;
    }
}

// ============================================================
// FILTRO POR CANDIDATO (padrão 22022)
// ============================================================
$filtroNumero = isset($_GET['numero']) ? (int)$_GET['numero'] : 22022;
$soTestes     = isset($_GET['so_testes']) && $_GET['so_testes'] === '1';

$numerosDisponiveis = $pdo->query("
    SELECT DISTINCT numero_candidato, MIN(nomeCandidatoResp) AS nome
      FROM coordenadores
     WHERE numero_candidato > 0
     GROUP BY numero_candidato
     ORDER BY numero_candidato
")->fetchAll();

// Carrega toda a árvore
$coordenadores = [];
$liderancasPorCoord = [];
$liderancasSemCoord = [];
$equipesPorLider = [];
$equipesSemLider = [];
$membrosPorEquipe = [];
$membrosSemEquipePorLider = [];
$todasEquipesDestino = [];
$todasLiderancasDestino = [];

$totalLiderancas = 0;
$totalEquipes    = 0;
$totalMembros    = 0;

if ($temTabEquipes && $temColEquipe) {
    $whereC = ["c.ativo = 1"];
    $parsC  = [];
    if ($filtroNumero > 0) {
        $whereC[] = "c.numero_candidato = :num";
        $parsC[':num'] = $filtroNumero;
    }
    if ($soTestes) {
        $whereC[] = "c.nome LIKE '%[TESTE]%'";
    }
    $stC = $pdo->prepare("SELECT c.id, c.nome, c.numero_candidato, c.ano_campanha FROM coordenadores c WHERE " . implode(' AND ', $whereC) . " ORDER BY c.nome");
    $stC->execute($parsC);
    $coordenadores = $stC->fetchAll();

    $coordIds = array_column($coordenadores, 'id');
    $todosLiderIds = [];

    if ($coordIds) {
        $inC = implode(',', array_map('intval', $coordIds));
        $liderancas = $pdo->query("SELECT id, coordenador_id, nome FROM liderancas WHERE ativo = 1 AND coordenador_id IN ($inC) ORDER BY nome")->fetchAll();
        foreach ($liderancas as $l) {
            $liderancasPorCoord[$l['coordenador_id']][] = $l;
            $todosLiderIds[] = (int)$l['id'];
        }
    }

    $sqlSemC = "SELECT id, coordenador_id, nome FROM liderancas WHERE ativo = 1 AND coordenador_id IS NULL";
    if ($soTestes) $sqlSemC .= " AND nome LIKE '%[TESTE]%'";
    $sqlSemC .= " ORDER BY nome";
    $liderancasSemCoord = $pdo->query($sqlSemC)->fetchAll();
    foreach ($liderancasSemCoord as $l) {
        $todosLiderIds[] = (int)$l['id'];
    }

    $todasLiderancasDestino = $pdo->query("
        SELECT l.id, l.nome, c.nome AS coord_nome
          FROM liderancas l
          LEFT JOIN coordenadores c ON c.id = l.coordenador_id
         WHERE l.ativo = 1
         ORDER BY l.nome
    ")->fetchAll();

    $totalLiderancas = count(array_unique($todosLiderIds));

    if ($todosLiderIds) {
        $inL = implode(',', array_unique($todosLiderIds));
        $equipes = $pdo->query("SELECT id, lider_id, nome, responsavel_membro_id FROM lideranca_equipes WHERE ativo = 1 AND lider_id IN ($inL) ORDER BY nome")->fetchAll();
        foreach ($equipes as $e) {
            $equipesPorLider[$e['lider_id']][] = $e;
            $todasEquipesDestino[] = ['id' => (int)$e['id'], 'nome' => $e['nome']];
            $totalEquipes++;
        }

        // Indexa por id do membro para evitar duplicação
        $membros = $pdo->query("SELECT id, lider_id, equipe_id, nome, telefone, expectativa_votos FROM lideranca_membros WHERE ativo = 1 AND lider_id IN ($inL) ORDER BY nome")->fetchAll();
        foreach ($membros as $m) {
            $totalMembros++;
            if (!empty($m['equipe_id'])) {
                $membrosPorEquipe[$m['equipe_id']][$m['id']] = $m;
            } else {
                $membrosSemEquipePorLider[$m['lider_id']][$m['id']] = $m;
            }
        }
    }

    $sqlSemL = "SELECT id, lider_id, nome, responsavel_membro_id FROM lideranca_equipes WHERE ativo = 1 AND lider_id IS NULL";
    if ($soTestes) $sqlSemL .= " AND nome LIKE '%[TESTE]%'";
    $sqlSemL .= " ORDER BY nome";
    $equipesSemLider = $pdo->query($sqlSemL)->fetchAll();

    if ($equipesSemLider) {
        $eqIdsSemL = implode(',', array_map('intval', array_column($equipesSemLider, 'id')));
        foreach ($equipesSemLider as $e) {
            $todasEquipesDestino[] = ['id' => (int)$e['id'], 'nome' => $e['nome'] . ' (Sem liderança)'];
            $totalEquipes++;
        }
        foreach ($pdo->query("SELECT id, lider_id, equipe_id, nome, telefone, expectativa_votos FROM lideranca_membros WHERE ativo = 1 AND equipe_id IN ($eqIdsSemL) ORDER BY nome")->fetchAll() as $m) {
            if (!isset($membrosPorEquipe[$m['equipe_id']][$m['id']])) {
                $totalMembros++;
            }
            $membrosPorEquipe[$m['equipe_id']][$m['id']] = $m;
        }
    }

    // Converte as chaves associativas (id do membro) de volta para listas simples (JSON array)
    $membrosPorEquipe = array_map('array_values', $membrosPorEquipe);
    $membrosSemEquipePorLider = array_map('array_values', $membrosSemEquipePorLider);
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Organograma Interativo — Eleições</title>
<style>
    :root {
        --bg: #f1f5f9;
        --surface: #ffffff;
        --border: #e2e8f0;
        --text: #1e293b;
        --muted: #64748b;
        --coord: #2563eb;
        --coord-bg: #eff6ff;
        --lider: #d97706;
        --lider-bg: #fffbeb;
        --equipe: #0891b2;
        --equipe-bg: #ecfeff;
        --danger: #dc2626;
        --danger-bg: #fef2f2;
        --success: #16a34a;
        --shadow-sm: 0 1px 3px rgba(15,23,42,.06), 0 1px 2px rgba(15,23,42,.04);
        --shadow-md: 0 6px 16px rgba(15,23,42,.08);
    }

    * { box-sizing: border-box; }
    body {
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, Arial, sans-serif;
        margin: 0;
        padding: 20px 24px 40px;
        background: var(--bg);
        color: var(--text);
        line-height: 1.4;
    }

    .container { max-width: 1440px; margin: 0 auto; }

    /* NAVEGAÇÃO SUPERIOR */
    .topbar-nav {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 16px;
    }
    .nav-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 12px;
        background: var(--surface);
        color: var(--text);
        text-decoration: none;
        font-size: 13px;
        font-weight: 500;
        border: 1px solid var(--border);
        border-radius: 6px;
        box-shadow: var(--shadow-sm);
        transition: all .15s;
    }
    .nav-pill:hover {
        border-color: var(--coord);
        color: var(--coord);
        background: var(--coord-bg);
    }

    /* CABEÇALHO */
    .page-header {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: flex-end;
        gap: 16px;
        margin-bottom: 18px;
    }
    .page-header h1 {
        margin: 0;
        font-size: 24px;
        font-weight: 700;
        color: #0f172a;
        letter-spacing: -0.02em;
    }
    .page-header .sub {
        color: var(--muted);
        font-size: 13.5px;
        margin-top: 4px;
    }

    /* KPIs COMPACTOS */
    .kpis {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
    }
    .kpi {
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: 8px;
        padding: 8px 14px;
        min-width: 108px;
        box-shadow: var(--shadow-sm);
        text-align: center;
    }
    .kpi .num { font-size: 20px; font-weight: 700; color: #0f172a; line-height: 1.1; }
    .kpi .lbl { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: var(--muted); margin-top: 2px; }
    .kpi.c .num { color: var(--coord); }
    .kpi.l .num { color: var(--lider); }
    .kpi.e .num { color: var(--equipe); }

    /* BARRA DE FILTROS E AÇÕES */
    .toolbar {
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: 10px;
        padding: 12px 16px;
        box-shadow: var(--shadow-sm);
        margin-bottom: 22px;
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 12px;
    }
    .toolbar .field {
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .toolbar label { font-size: 13px; font-weight: 600; color: #334155; }
    .toolbar select {
        padding: 7px 12px;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        font-size: 13px;
        background: #fff;
        color: var(--text);
        min-width: 220px;
    }
    .btn-refresh {
        padding: 7px 14px;
        border: 1px solid #cbd5e1;
        background: #fff;
        color: var(--text);
        border-radius: 6px;
        font-size: 13px;
        font-weight: 500;
        cursor: pointer;
        transition: all .15s;
    }
    .btn-refresh:hover { background: #f8fafc; border-color: #94a3b8; }

    .btn-novo {
        padding: 7px 14px;
        border: none;
        border-radius: 6px;
        font-size: 13px;
        font-weight: 600;
        color: #fff;
        cursor: pointer;
        transition: opacity .15s;
        display: inline-flex;
        align-items: center;
        gap: 5px;
    }
    .btn-novo:hover { opacity: 0.9; }
    .btn-novo-coord { background: var(--coord); }
    .btn-novo-lider { background: var(--lider); }

    .legenda {
        margin-left: auto;
        display: flex;
        flex-wrap: wrap;
        gap: 14px;
        font-size: 12px;
        color: var(--muted);
        align-items: center;
    }
    .leg-item { display: inline-flex; align-items: center; gap: 6px; }
    .leg-square {
        width: 13px; height: 13px;
        border: 2px solid var(--lider);
        background: var(--lider-bg);
    }
    .leg-circle {
        width: 14px; height: 14px;
        border-radius: 50%;
        border: 2px solid var(--equipe);
        background: var(--equipe-bg);
    }

    /* BOARD DE COORDENADORES */
    .board {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(490px, 1fr));
        gap: 20px;
        align-items: start;
    }
    @media (max-width: 560px) {
        .board { grid-template-columns: 1fr; }
    }

    /* CARD COORDENADOR */
    .coord-card {
        background: var(--surface);
        border: 1px solid var(--border);
        border-top: 4px solid var(--coord);
        border-radius: 10px;
        box-shadow: var(--shadow-sm);
        overflow: hidden;
        transition: box-shadow .15s, border-color .15s, background .15s;
    }
    .coord-card:hover { box-shadow: var(--shadow-md); }
    .coord-card.sem-coord {
        border-top-color: #64748b;
        background: #f8fafc;
    }
    .coord-header {
        background: linear-gradient(to right, #eff6ff, #f8fafc);
        padding: 13px 16px;
        border-bottom: 1px solid var(--border);
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 10px;
    }
    .coord-card.sem-coord .coord-header {
        background: #f1f5f9;
    }
    .coord-title {
        font-weight: 700;
        font-size: 14.5px;
        color: #1e40af;
        display: flex;
        align-items: center;
        gap: 8px;
        min-width: 0;
    }
    .coord-title span {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .coord-card.sem-coord .coord-title { color: #475569; }
    .coord-actions {
        display: flex;
        align-items: center;
        gap: 6px;
        flex-shrink: 0;
    }
    .coord-body {
        padding: 14px;
        min-height: 80px;
        display: flex;
        flex-direction: column;
        gap: 14px;
    }

    /* LIDERANÇA = BLOCO QUADRADO */
    .lider-card {
        background: #ffffff;
        border: 1.5px solid #f59e0b;
        border-left: 5px solid var(--lider);
        border-radius: 0;
        padding: 12px 14px 14px;
        box-shadow: var(--shadow-sm);
        transition: box-shadow .15s, background .15s, opacity .15s;
    }
    .lider-card:hover { box-shadow: 0 3px 10px rgba(217,119,6,.12); }
    .lider-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 8px;
        cursor: grab;
        padding-bottom: 10px;
        margin-bottom: 12px;
        border-bottom: 1px solid #fde68a;
        flex-wrap: wrap;
    }
    .lider-header:active { cursor: grabbing; }
    .lider-name {
        font-weight: 700;
        font-size: 13px;
        color: #92400e;
        display: flex;
        align-items: center;
        gap: 6px;
        min-width: 0;
    }
    .grip { color: #cbd5e1; font-size: 14px; letter-spacing: -1px; }

    /* EQUIPES = BLOCOS REDONDOS */
    .equipes-wrap {
        display: flex;
        flex-wrap: wrap;
        gap: 14px;
        align-items: center;
        min-height: 44px;
    }
    .equipe-circle {
        width: 118px;
        height: 118px;
        border-radius: 50%;
        background: radial-gradient(circle at 30% 30%, #ffffff, #e0f7fa);
        border: 2.5px solid var(--equipe);
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        text-align: center;
        padding: 10px;
        cursor: pointer;
        position: relative;
        box-shadow: 0 2px 6px rgba(8,145,178,.12);
        transition: transform .15s, box-shadow .15s, border-color .15s;
        user-select: none;
    }
    .equipe-circle:hover {
        transform: translateY(-2px) scale(1.04);
        box-shadow: 0 8px 18px rgba(8,145,178,.22);
    }
    .equipe-circle.sem-equipe {
        background: #f8fafc;
        border: 2px dashed #94a3b8;
        box-shadow: none;
    }
    .equipe-circle.sem-equipe:hover {
        border-color: #64748b;
        background: #f1f5f9;
        box-shadow: 0 4px 10px rgba(100,116,139,.15);
    }
    .equipe-circle .eq-icon { font-size: 16px; line-height: 1; margin-bottom: 3px; }
    .equipe-circle .eq-nome {
        font-size: 11px;
        font-weight: 700;
        color: #155e75;
        line-height: 1.2;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
        max-width: 96px;
    }
    .equipe-circle.sem-equipe .eq-nome { color: #475569; }
    .equipe-circle .eq-qtd {
        font-size: 10.5px;
        font-weight: 600;
        color: #0e7490;
        margin-top: 5px;
        background: rgba(255,255,255,.92);
        padding: 1px 8px;
        border-radius: 999px;
        border: 1px solid #bae6fd;
    }
    .equipe-circle.sem-equipe .eq-qtd {
        color: #475569;
        border-color: #cbd5e1;
    }
    .equipe-circle .btn-eq-rem {
        position: absolute;
        top: 0;
        right: 0;
        width: 24px;
        height: 24px;
        border-radius: 50%;
        border: 1px solid #fecaca;
        background: var(--danger-bg);
        color: var(--danger);
        font-size: 11px;
        font-weight: 700;
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 0;
        opacity: 0.78;
        transition: all .15s;
    }
    .equipe-circle:hover .btn-eq-rem { opacity: 1; }
    .equipe-circle .btn-eq-rem:hover {
        background: var(--danger);
        color: #fff;
        border-color: var(--danger);
        transform: scale(1.1);
    }

    /* BADGES E BOTÕES */
    .badge-cnt {
        background: #e2e8f0;
        color: #334155;
        font-size: 11px;
        font-weight: 600;
        padding: 2px 8px;
        border-radius: 999px;
    }
    .btn-acao-del {
        background: var(--danger-bg);
        color: var(--danger);
        border: 1px solid #fecaca;
        border-radius: 5px;
        padding: 3px 8px;
        font-size: 11px;
        font-weight: 600;
        cursor: pointer;
        transition: all .15s;
    }
    .btn-acao-del:hover {
        background: var(--danger);
        color: #fff;
        border-color: var(--danger);
    }
    .btn-acao-coord {
        background: var(--coord-bg);
        color: var(--coord);
        border: 1px solid #bfdbfe;
        border-radius: 5px;
        padding: 3px 8px;
        font-size: 11px;
        font-weight: 600;
        cursor: pointer;
        transition: all .15s;
    }
    .btn-acao-coord:hover {
        background: var(--coord);
        color: #fff;
        border-color: var(--coord);
    }
    .vazio {
        color: #94a3b8;
        font-size: 12.5px;
        font-style: italic;
        text-align: center;
        padding: 16px;
        border: 1px dashed #cbd5e1;
        border-radius: 6px;
        background: #f8fafc;
    }

    /* DRAG & DROP */
    .dragging { opacity: 0.4; }
    .drop-over {
        outline: 2px dashed var(--coord) !important;
        background: #eff6ff !important;
    }
    .drop-over-lider {
        outline: 2.5px dashed var(--lider) !important;
        background: #fffbeb !important;
    }

    /* MODAL */
    .modal-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(15,23,42,.55);
        backdrop-filter: blur(2px);
        z-index: 2000;
        align-items: center;
        justify-content: center;
        padding: 20px;
    }
    .modal-overlay.aberto { display: flex; }
    .modal {
        background: var(--surface);
        width: 100%;
        max-width: 600px;
        max-height: 85vh;
        border-radius: 10px;
        overflow: hidden;
        display: flex;
        flex-direction: column;
        box-shadow: 0 20px 40px rgba(15,23,42,.3);
    }
    .modal-header {
        background: #0e7490;
        color: #fff;
        padding: 15px 20px;
        display: flex;
        justify-content: space-between;
        align-items: center;
    }
    .modal-header h2 { margin: 0; font-size: 16px; font-weight: 600; }
    .modal-header .fechar {
        background: rgba(255,255,255,.15);
        border: none;
        color: #fff;
        width: 30px;
        height: 30px;
        border-radius: 6px;
        font-size: 20px;
        line-height: 1;
        cursor: pointer;
    }
    .modal-header .fechar:hover { background: rgba(255,255,255,.28); }
    .modal-body { padding: 8px 20px 18px; overflow-y: auto; }
    .form-group { margin-bottom: 14px; }
    .form-group label {
        display: block;
        font-size: 13px;
        font-weight: 600;
        color: #334155;
        margin-bottom: 6px;
    }
    .form-group input,
    .form-group select {
        width: 100%;
        padding: 8px 10px;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        font-size: 13.5px;
        background: #fff;
    }
    .modal-rename-box {
        background: #f0f9ff;
        border: 1px solid #bae6fd;
        border-radius: 8px;
        padding: 10px 12px;
        margin: 12px 0 8px;
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 8px;
    }
    .modal-rename-box label {
        font-size: 12.5px;
        font-weight: 700;
        color: #0e7490;
        white-space: nowrap;
    }
    .modal-rename-box input[type="text"] {
        flex: 1;
        min-width: 180px;
        padding: 6px 10px;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        font-size: 12.5px;
        background: #fff;
    }
    .btn-salvar-nome {
        padding: 6px 14px;
        background: var(--equipe);
        color: #fff;
        border: none;
        border-radius: 6px;
        font-size: 12.5px;
        font-weight: 600;
        cursor: pointer;
        transition: opacity .15s;
    }
    .btn-salvar-nome:hover { opacity: 0.9; }
    .modal-lider-box {
        background: #f8fafc;
        border: 1px solid var(--border);
        border-radius: 8px;
        padding: 12px;
        margin: 12px 0 8px;
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 10px;
    }
    .modal-lider-box label {
        font-size: 12.5px;
        font-weight: 700;
        color: #92400e;
        white-space: nowrap;
    }
    .modal-lider-box select {
        flex: 1;
        min-width: 180px;
        padding: 6px 10px;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        font-size: 12.5px;
        background: #fff;
    }
    .btn-aplicar-lider {
        padding: 6px 14px;
        background: var(--lider);
        color: #fff;
        border: none;
        border-radius: 6px;
        font-size: 12.5px;
        font-weight: 600;
        cursor: pointer;
        transition: opacity .15s;
    }
    .btn-aplicar-lider:hover { opacity: 0.9; }
    .btn-excluir-equipe {
        padding: 6px 12px;
        background: var(--danger-bg);
        color: var(--danger);
        border: 1px solid #fecaca;
        border-radius: 6px;
        font-size: 12.5px;
        font-weight: 600;
        cursor: pointer;
        transition: all .15s;
    }
    .btn-excluir-equipe:hover {
        background: var(--danger);
        color: #fff;
        border-color: var(--danger);
    }
    .membro-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        padding: 10px 6px;
        border-bottom: 1px solid var(--border);
        font-size: 13px;
    }
    .membro-row:last-child { border-bottom: none; }
    .membro-row .info strong { color: #0f172a; font-weight: 600; }
    .membro-row .info small { color: var(--muted); display: block; font-size: 11.5px; margin-top: 2px; }
    .membro-row select {
        padding: 6px 8px;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        font-size: 12px;
        background: #fff;
        max-width: 210px;
    }
    .tag-resp {
        background: #fef3c7;
        color: #92400e;
        border: 1px solid #fde68a;
        padding: 1px 7px;
        border-radius: 999px;
        font-size: 10.5px;
        font-weight: 600;
        margin-left: 6px;
    }

    /* TOAST */
    .toast {
        position: fixed;
        bottom: 24px;
        right: 24px;
        z-index: 9999;
        padding: 12px 18px;
        border-radius: 8px;
        color: #fff;
        font-size: 13.5px;
        font-weight: 500;
        box-shadow: 0 10px 25px rgba(15,23,42,.25);
        display: none;
    }
    .toast.ok   { background: var(--success); }
    .toast.erro { background: var(--danger); }
</style>
</head>
<body>
<div class="container">

    <nav class="topbar-nav">
        <a href="gerenciar_equipes.php" class="nav-pill">← Gerenciar Equipes</a>
        <a href="gerar_dados_teste.php" class="nav-pill">🧪 Gerar Dados de Teste</a>
        <a href="cadastrar_liderancas.php" class="nav-pill">📋 Lideranças</a>
        <a href="index_card.php" class="nav-pill">🏠 Menu principal</a>
    </nav>

    <header class="page-header">
        <div>
            <h1>Organograma Interativo</h1>
            <div class="sub">
                Arraste <b>lideranças</b> para coordenadores ou <b>equipes</b> para lideranças.
                Clique em uma <b>equipe</b> para visualizar membros, renomear, definir a liderança de todos ou excluir a equipe.
            </div>
        </div>
        <div class="kpis">
            <div class="kpi c">
                <div class="num"><?= count($coordenadores) ?></div>
                <div class="lbl">Coordenadores</div>
            </div>
            <div class="kpi l">
                <div class="num"><?= $totalLiderancas ?></div>
                <div class="lbl">Lideranças</div>
            </div>
            <div class="kpi e">
                <div class="num"><?= $totalEquipes ?></div>
                <div class="lbl">Equipes</div>
            </div>
            <div class="kpi">
                <div class="num"><?= $totalMembros ?></div>
                <div class="lbl">Membros</div>
            </div>
        </div>
    </header>

    <?php if (!$temTabEquipes || !$temColEquipe): ?>
        <div style="background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;padding:16px;border-radius:8px;">
            ⚠️ A tabela <code>lideranca_equipes</code> ou a coluna <code>lideranca_membros.equipe_id</code> ainda não existe. Rode o SQL primeiro.
        </div>
    <?php else: ?>

    <form method="get" class="toolbar">
        <div class="field">
            <label for="numero">Candidato</label>
            <select name="numero" id="numero" onchange="this.form.submit()">
                <option value="0">— Todos os candidatos —</option>
                <?php foreach ($numerosDisponiveis as $nd): ?>
                    <option value="<?= (int)$nd['numero_candidato'] ?>" <?= ((int)$nd['numero_candidato'] === $filtroNumero) ? 'selected' : '' ?>>
                        Nº <?= (int)$nd['numero_candidato'] ?> — <?= htmlspecialchars($nd['nome'] ?? '') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <label style="font-weight:500;cursor:pointer;display:inline-flex;align-items:center;gap:6px;">
            <input type="checkbox" name="so_testes" value="1" <?= $soTestes ? 'checked' : '' ?> onchange="this.form.submit()">
            Apenas <code>[TESTE]</code>
        </label>

        <button type="button" class="btn-refresh" onclick="location.reload()">🔄 Atualizar</button>

        <?php if ($__ehAdmin): ?>
            <button type="button" class="btn-novo btn-novo-coord" onclick="abrirModalNovoCoord()">
                ➕ Novo Coordenador
            </button>
            <button type="button" class="btn-novo btn-novo-lider" onclick="abrirModalNovaLider()">
                ➕ Nova Liderança
            </button>
        <?php endif; ?>

        <div class="legenda">
            <span class="leg-item"><span class="leg-square"></span> Liderança</span>
            <span class="leg-item"><span class="leg-circle"></span> Equipe</span>
        </div>
    </form>

    <?php if (!$coordenadores && !$liderancasSemCoord && !$equipesSemLider): ?>
        <div class="vazio" style="padding:36px;font-size:14px;">
            Nenhum registro encontrado para este filtro. Use os botões <b>Novo Coordenador</b> / <b>Nova Liderança</b> acima ou <a href="gerar_dados_teste.php">gerar_dados_teste.php</a>.
        </div>
    <?php else: ?>

    <div class="board">
    <?php foreach ($coordenadores as $coord): ?>
        <?php $lids = $liderancasPorCoord[$coord['id']] ?? []; ?>
        <div class="coord-card" data-drop="coordenador" data-coord-id="<?= (int)$coord['id'] ?>">
            <div class="coord-header">
                <div class="coord-title" title="<?= htmlspecialchars($coord['nome']) ?>">
                    👔 <span><?= htmlspecialchars($coord['nome']) ?></span>
                </div>
                <div class="coord-actions">
                    <span class="badge-cnt"><?= count($lids) ?> lid.</span>
                    <?php if ($__ehAdmin): ?>
                        <button type="button"
                                class="btn-acao-del"
                                title="Excluir este coordenador"
                                onclick="excluirCoordenador(event, <?= (int)$coord['id'] ?>, '<?= htmlspecialchars(addslashes($coord['nome'])) ?>')">
                            ✖ Excluir
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="coord-body">
                <?php if (!$lids): ?>
                    <div class="vazio">Solte uma liderança aqui</div>
                <?php endif; ?>

                <?php foreach ($lids as $lid): ?>
                    <?php
                        $eqs   = $equipesPorLider[$lid['id']] ?? [];
                        $semEq = $membrosSemEquipePorLider[$lid['id']] ?? [];
                    ?>
                    <div class="lider-card"
                         draggable="true"
                         data-drag="lideranca"
                         data-lider-id="<?= (int)$lid['id'] ?>"
                         data-drop="lideranca">
                        <div class="lider-header">
                            <div class="lider-name">
                                <span class="grip">⋮⋮</span>
                                👤 <?= htmlspecialchars($lid['nome']) ?>
                            </div>
                            <div class="coord-actions">
                                <span class="badge-cnt"><?= count($eqs) ?> eq.</span>
                                <?php if ($__ehAdmin): ?>
                                    <button type="button"
                                            class="btn-acao-coord"
                                            title="Associar ou trocar coordenador"
                                            onclick="abrirModalCoord(event, <?= (int)$lid['id'] ?>, <?= (int)$coord['id'] ?>, '<?= htmlspecialchars(addslashes($lid['nome'])) ?>')">
                                        👔 Coord.
                                    </button>
                                    <button type="button"
                                            class="btn-acao-del"
                                            title="Remover liderança do coordenador"
                                            onclick="removerLiderancaCoord(event, <?= (int)$lid['id'] ?>, '<?= htmlspecialchars(addslashes($lid['nome'])) ?>')">
                                        ✖ Remover
                                    </button>
                                    <button type="button"
                                            class="btn-acao-del"
                                            title="Excluir esta liderança"
                                            onclick="excluirLideranca(event, <?= (int)$lid['id'] ?>, '<?= htmlspecialchars(addslashes($lid['nome'])) ?>')">
                                        ✖ Excluir
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="equipes-wrap">
                            <?php foreach ($eqs as $eq): ?>
                                <?php $mbs = $membrosPorEquipe[$eq['id']] ?? []; ?>
                                <div class="equipe-circle"
                                     draggable="true"
                                     data-drag="equipe"
                                     data-equipe-id="<?= (int)$eq['id'] ?>"
                                     data-lider-id="<?= (int)$lid['id'] ?>"
                                     data-drop="equipe"
                                     title="<?= htmlspecialchars($eq['nome']) ?> — clique para ver membros"
                                     onclick="abrirModalEquipe(<?= (int)$eq['id'] ?>, <?= (int)$lid['id'] ?>, '<?= htmlspecialchars(addslashes($eq['nome'])) ?>', <?= (int)($eq['responsavel_membro_id'] ?? 0) ?>)">
                                    <?php if ($__ehAdmin): ?>
                                        <button type="button"
                                                class="btn-eq-rem"
                                                title="Remover equipe desta liderança"
                                                onclick="removerEquipeLider(event, <?= (int)$eq['id'] ?>, '<?= htmlspecialchars(addslashes($eq['nome'])) ?>')">
                                            ×
                                        </button>
                                    <?php endif; ?>
                                    <span class="eq-icon">🧩</span>
                                    <span class="eq-nome"><?= htmlspecialchars($eq['nome']) ?></span>
                                    <span class="eq-qtd"><?= count($mbs) ?> mbr.</span>
                                </div>
                            <?php endforeach; ?>

                            <div class="equipe-circle sem-equipe"
                                 data-drop="equipe"
                                 data-equipe-id="0"
                                 data-lider-id="<?= (int)$lid['id'] ?>"
                                 title="Clique para ver membros sem equipe"
                                 onclick="abrirModalSemEquipe(<?= (int)$lid['id'] ?>, '<?= htmlspecialchars(addslashes($lid['nome'])) ?>')">
                                <span class="eq-icon">📦</span>
                                <span class="eq-nome">Sem equipe</span>
                                <span class="eq-qtd"><?= count($semEq) ?> mbr.</span>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>

    <?php if (!empty($liderancasSemCoord)): ?>
        <div class="coord-card sem-coord">
            <div class="coord-header">
                <div class="coord-title">📦 <span>Lideranças sem coordenador</span></div>
                <span class="badge-cnt"><?= count($liderancasSemCoord) ?> lid.</span>
            </div>
            <div class="coord-body">
                <?php foreach ($liderancasSemCoord as $lid): ?>
                    <?php
                        $eqs   = $equipesPorLider[$lid['id']] ?? [];
                        $semEq = $membrosSemEquipePorLider[$lid['id']] ?? [];
                    ?>
                    <div class="lider-card"
                         draggable="true"
                         data-drag="lideranca"
                         data-lider-id="<?= (int)$lid['id'] ?>"
                         data-drop="lideranca">
                        <div class="lider-header">
                            <div class="lider-name">
                                <span class="grip">⋮⋮</span>
                                👤 <?= htmlspecialchars($lid['nome']) ?>
                            </div>
                            <div class="coord-actions">
                                <span class="badge-cnt"><?= count($eqs) ?> eq.</span>
                                <?php if ($__ehAdmin): ?>
                                    <button type="button"
                                            class="btn-acao-coord"
                                            title="Associar a um coordenador"
                                            onclick="abrirModalCoord(event, <?= (int)$lid['id'] ?>, 0, '<?= htmlspecialchars(addslashes($lid['nome'])) ?>')">
                                        👔 Associar Coord.
                                    </button>
                                    <button type="button"
                                            class="btn-acao-del"
                                            title="Excluir esta liderança"
                                            onclick="excluirLideranca(event, <?= (int)$lid['id'] ?>, '<?= htmlspecialchars(addslashes($lid['nome'])) ?>')">
                                        ✖ Excluir
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="equipes-wrap">
                            <?php foreach ($eqs as $eq): ?>
                                <?php $mbs = $membrosPorEquipe[$eq['id']] ?? []; ?>
                                <div class="equipe-circle"
                                     draggable="true"
                                     data-drag="equipe"
                                     data-equipe-id="<?= (int)$eq['id'] ?>"
                                     data-lider-id="<?= (int)$lid['id'] ?>"
                                     data-drop="equipe"
                                     onclick="abrirModalEquipe(<?= (int)$eq['id'] ?>, <?= (int)$lid['id'] ?>, '<?= htmlspecialchars(addslashes($eq['nome'])) ?>', <?= (int)($eq['responsavel_membro_id'] ?? 0) ?>)">
                                    <?php if ($__ehAdmin): ?>
                                        <button type="button"
                                                class="btn-eq-rem"
                                                title="Remover equipe desta liderança"
                                                onclick="removerEquipeLider(event, <?= (int)$eq['id'] ?>, '<?= htmlspecialchars(addslashes($eq['nome'])) ?>')">
                                            ×
                                        </button>
                                    <?php endif; ?>
                                    <span class="eq-icon">🧩</span>
                                    <span class="eq-nome"><?= htmlspecialchars($eq['nome']) ?></span>
                                    <span class="eq-qtd"><?= count($mbs) ?> mbr.</span>
                                </div>
                            <?php endforeach; ?>

                            <div class="equipe-circle sem-equipe"
                                 data-drop="equipe"
                                 data-equipe-id="0"
                                 data-lider-id="<?= (int)$lid['id'] ?>"
                                 onclick="abrirModalSemEquipe(<?= (int)$lid['id'] ?>, '<?= htmlspecialchars(addslashes($lid['nome'])) ?>')">
                                <span class="eq-icon">📦</span>
                                <span class="eq-nome">Sem equipe</span>
                                <span class="eq-qtd"><?= count($semEq) ?> mbr.</span>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if (!empty($equipesSemLider)): ?>
        <div class="coord-card sem-coord">
            <div class="coord-header">
                <div class="coord-title">📦 <span>Equipes sem liderança</span></div>
                <span class="badge-cnt"><?= count($equipesSemLider) ?> eq.</span>
            </div>
            <div class="coord-body">
                <div class="equipes-wrap">
                    <?php foreach ($equipesSemLider as $eq): ?>
                        <?php $mbs = $membrosPorEquipe[$eq['id']] ?? []; ?>
                        <div class="equipe-circle"
                             draggable="true"
                             data-drag="equipe"
                             data-equipe-id="<?= (int)$eq['id'] ?>"
                             data-lider-id="0"
                             data-drop="equipe"
                             title="<?= htmlspecialchars($eq['nome']) ?> — clique para ver membros"
                             onclick="abrirModalEquipe(<?= (int)$eq['id'] ?>, 0, '<?= htmlspecialchars(addslashes($eq['nome'])) ?>', <?= (int)($eq['responsavel_membro_id'] ?? 0) ?>)">
                            <span class="eq-icon">🧩</span>
                            <span class="eq-nome"><?= htmlspecialchars($eq['nome']) ?></span>
                            <span class="eq-qtd"><?= count($mbs) ?> mbr.</span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
    </div>

    <?php endif; ?>
    <?php endif; ?>
</div>

<!-- MODAL DE MEMBROS DA EQUIPE -->
<div class="modal-overlay" id="modal-membros" onclick="if(event.target===this) fecharModal()">
    <div class="modal">
        <div class="modal-header">
            <h2 id="modal-titulo">Membros da Equipe</h2>
            <button type="button" class="fechar" onclick="fecharModal()">&times;</button>
        </div>
        <div class="modal-body" id="modal-lista"></div>
    </div>
</div>

<!-- MODAL ASSOCIAR LIDERANÇA A COORDENADOR -->
<div class="modal-overlay" id="modal-coord" onclick="if(event.target===this) fecharModalCoord()">
    <div class="modal" style="max-width:460px;">
        <div class="modal-header" style="background:var(--coord);">
            <h2 id="modal-coord-titulo">Associar Coordenador</h2>
            <button type="button" class="fechar" onclick="fecharModalCoord()">&times;</button>
        </div>
        <div class="modal-body" style="padding:16px 20px;">
            <input type="hidden" id="mc-lider-id" value="0">
            <div class="form-group">
                <label for="mc-coord-select">Selecione o coordenador para esta liderança:</label>
                <select id="mc-coord-select">
                    <option value="0">📦 Sem coordenador</option>
                    <?php foreach ($coordenadores as $cOpt): ?>
                        <option value="<?= (int)$cOpt['id'] ?>">
                            👔 <?= htmlspecialchars($cOpt['nome']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;">
                <button type="button" class="btn-refresh" onclick="fecharModalCoord()">Cancelar</button>
                <button type="button" class="btn-aplicar-lider" style="background:var(--coord);" onclick="salvarCoordLideranca()">
                    Salvar
                </button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL NOVO COORDENADOR -->
<div class="modal-overlay" id="modal-novo-coord" onclick="if(event.target===this) fecharModalNovoCoord()">
    <div class="modal" style="max-width:460px;">
        <div class="modal-header" style="background:var(--coord);">
            <h2>➕ Novo Coordenador</h2>
            <button type="button" class="fechar" onclick="fecharModalNovoCoord()">&times;</button>
        </div>
        <div class="modal-body" style="padding:16px 20px;">
            <div class="form-group">
                <label for="nc-nome">Nome do Coordenador *</label>
                <input type="text" id="nc-nome" placeholder="Ex.: João Silva" maxlength="150"
                       onkeydown="if(event.key==='Enter'){ event.preventDefault(); salvarNovoCoord(); }">
            </div>
            <div class="form-group">
                <label for="nc-numero">Número do Candidato</label>
                <input type="number" id="nc-numero" value="<?= (int)$filtroNumero ?>" placeholder="Ex.: 22022">
            </div>
            <div class="form-group">
                <label for="nc-ano">Ano da Campanha</label>
                <input type="number" id="nc-ano" value="<?= date('Y') ?>">
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;">
                <button type="button" class="btn-refresh" onclick="fecharModalNovoCoord()">Cancelar</button>
                <button type="button" class="btn-aplicar-lider" style="background:var(--coord);" onclick="salvarNovoCoord()">
                    Cadastrar
                </button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL NOVA LIDERANÇA -->
<div class="modal-overlay" id="modal-nova-lider" onclick="if(event.target===this) fecharModalNovaLider()">
    <div class="modal" style="max-width:460px;">
        <div class="modal-header" style="background:var(--lider);">
            <h2>➕ Nova Liderança</h2>
            <button type="button" class="fechar" onclick="fecharModalNovaLider()">&times;</button>
        </div>
        <div class="modal-body" style="padding:16px 20px;">
            <div class="form-group">
                <label for="nl-nome">Nome da Liderança *</label>
                <input type="text" id="nl-nome" placeholder="Ex.: Maria Souza" maxlength="150"
                       onkeydown="if(event.key==='Enter'){ event.preventDefault(); salvarNovaLider(); }">
            </div>
            <div class="form-group">
                <label for="nl-coord">Coordenador (opcional)</label>
                <select id="nl-coord">
                    <option value="0">📦 Sem coordenador</option>
                    <?php foreach ($coordenadores as $cOpt): ?>
                        <option value="<?= (int)$cOpt['id'] ?>">
                            👔 <?= htmlspecialchars($cOpt['nome']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:flex;justify-content:flex-end;gap:8px;">
                <button type="button" class="btn-refresh" onclick="fecharModalNovaLider()">Cancelar</button>
                <button type="button" class="btn-aplicar-lider" onclick="salvarNovaLider()">
                    Cadastrar
                </button>
            </div>
        </div>
    </div>
</div>

<div id="toast" class="toast"></div>

<script>
const PODE_EDITAR        = <?= $__ehAdmin ? 'true' : 'false' ?>;
const MEMBROS_EQUIPE     = <?= json_encode($membrosPorEquipe, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const MEMBROS_SEM_EQ     = <?= json_encode($membrosSemEquipePorLider, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const EQUIPES_DESTINO    = <?= json_encode($todasEquipesDestino, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const LIDERANCAS_DESTINO = <?= json_encode($todasLiderancasDestino, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

let dragData = null;

function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function toast(msg, ok = true) {
    const el = document.getElementById('toast');
    el.textContent = (ok ? '✔ ' : '✘ ') + msg;
    el.className = 'toast ' + (ok ? 'ok' : 'erro');
    el.style.display = 'block';
    clearTimeout(el._t);
    el._t = setTimeout(() => { el.style.display = 'none'; }, 2800);
}

function limparDestaques() {
    document.querySelectorAll('.drop-over, .drop-over-lider').forEach(el => {
        el.classList.remove('drop-over', 'drop-over-lider');
    });
}

// NOVO COORDENADOR
function abrirModalNovoCoord() {
    if (!PODE_EDITAR) { toast('Sem permissão.', false); return; }
    document.getElementById('nc-nome').value = '';
    document.getElementById('modal-novo-coord').classList.add('aberto');
    setTimeout(() => document.getElementById('nc-nome').focus(), 50);
}

function fecharModalNovoCoord() {
    document.getElementById('modal-novo-coord').classList.remove('aberto');
}

function salvarNovoCoord() {
    const nome = (document.getElementById('nc-nome').value || '').trim();
    const num  = document.getElementById('nc-numero').value || '0';
    const ano  = document.getElementById('nc-ano').value || '<?= date('Y') ?>';
    if (!nome) {
        toast('Informe o nome do coordenador.', false);
        document.getElementById('nc-nome').focus();
        return;
    }

    const fd = new FormData();
    fd.append('nome', nome);
    fd.append('numero_candidato', num);
    fd.append('ano_campanha', ano);

    fetch('organograma_drag.php?ajax=criar_coordenador', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(j => {
            if (j.ok) {
                toast(j.msg, true);
                setTimeout(() => location.reload(), 400);
            } else {
                toast(j.msg || 'Erro ao cadastrar coordenador.', false);
            }
        })
        .catch(() => toast('Erro de rede.', false));
}

// NOVA LIDERANÇA
function abrirModalNovaLider() {
    if (!PODE_EDITAR) { toast('Sem permissão.', false); return; }
    document.getElementById('nl-nome').value = '';
    document.getElementById('nl-coord').value = '0';
    document.getElementById('modal-nova-lider').classList.add('aberto');
    setTimeout(() => document.getElementById('nl-nome').focus(), 50);
}

function fecharModalNovaLider() {
    document.getElementById('modal-nova-lider').classList.remove('aberto');
}

function salvarNovaLider() {
    const nome    = (document.getElementById('nl-nome').value || '').trim();
    const coordId = document.getElementById('nl-coord').value || '0';
    if (!nome) {
        toast('Informe o nome da liderança.', false);
        document.getElementById('nl-nome').focus();
        return;
    }

    const fd = new FormData();
    fd.append('nome', nome);
    fd.append('coordenador_id', coordId);

    fetch('organograma_drag.php?ajax=criar_lideranca', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(j => {
            if (j.ok) {
                toast(j.msg, true);
                setTimeout(() => location.reload(), 400);
            } else {
                toast(j.msg || 'Erro ao cadastrar liderança.', false);
            }
        })
        .catch(() => toast('Erro de rede.', false));
}

function montarHtmlMembros(lista, respId, equipeAtualId, liderId) {
    if (!lista || !lista.length) {
        return '<div class="vazio" style="margin:12px 0;">Nenhum membro aqui.</div>';
    }
    return lista.map(m => {
        const isResp = (parseInt(respId) > 0 && parseInt(respId) === parseInt(m.id));
        let selectHtml = '';
        if (PODE_EDITAR) {
            selectHtml = `<select onchange="moverMembroModal(${m.id}, this.value, ${liderId})">`;
            selectHtml += `<option value="0" ${equipeAtualId === 0 ? 'selected' : ''}>📦 Sem equipe</option>`;
            EQUIPES_DESTINO.forEach(eq => {
                selectHtml += `<option value="${eq.id}" ${parseInt(eq.id) === parseInt(equipeAtualId) ? 'selected' : ''}>🧩 ${esc(eq.nome)}</option>`;
            });
            selectHtml += `</select>`;
        }
        return `
            <div class="membro-row">
                <div class="info">
                    <strong>${esc(m.nome)}</strong>${isResp ? '<span class="tag-resp">⭐ Responsável</span>' : ''}
                    <small>${m.telefone ? '📞 ' + esc(m.telefone) + ' · ' : ''}Expectativa: ${parseInt(m.expectativa_votos || 0)} votos</small>
                </div>
                <div>${selectHtml}</div>
            </div>
        `;
    }).join('');
}

function abrirModalEquipe(equipeId, liderId, nome, respId) {
    const lista = MEMBROS_EQUIPE[equipeId] || [];
    document.getElementById('modal-titulo').textContent = `🧩 ${nome} (${lista.length} membro${lista.length === 1 ? '' : 's'})`;

    let topoHtml = '';
    if (PODE_EDITAR) {
        const nomeEsc = String(nome).replace(/'/g, "\\'");
        topoHtml = `
            <div class="modal-rename-box">
                <label for="input-nome-equipe">✏️ Nome da equipe:</label>
                <input type="text" id="input-nome-equipe" value="${esc(nome)}" maxlength="150"
                       onkeydown="if(event.key==='Enter'){ event.preventDefault(); renomearEquipeModal(${equipeId}); }">
                <button type="button" class="btn-salvar-nome" onclick="renomearEquipeModal(${equipeId})">
                    Salvar nome
                </button>
            </div>
            <div class="modal-lider-box">
                <label for="select-lider-equipe">👤 Liderança de todos:</label>
                <select id="select-lider-equipe">
                    <option value="0" ${parseInt(liderId) === 0 ? 'selected' : ''}>📦 Sem liderança</option>
                    ${LIDERANCAS_DESTINO.map(l => `
                        <option value="${l.id}" ${parseInt(l.id) === parseInt(liderId) ? 'selected' : ''}>
                            ${esc(l.nome)}${l.coord_nome ? ' — (' + esc(l.coord_nome) + ')' : ' (Sem coord.)'}
                        </option>
                    `).join('')}
                </select>
                <button type="button" class="btn-aplicar-lider" onclick="moverEquipeModal(${equipeId})">
                    Aplicar
                </button>
                <button type="button" class="btn-excluir-equipe" title="Excluir esta equipe" onclick="excluirEquipe(${equipeId}, '${nomeEsc}')">
                    ✖ Excluir
                </button>
            </div>
        `;
    }

    document.getElementById('modal-lista').innerHTML = topoHtml + montarHtmlMembros(lista, respId, equipeId, liderId);
    document.getElementById('modal-membros').classList.add('aberto');
}

function renomearEquipeModal(equipeId) {
    const input = document.getElementById('input-nome-equipe');
    const novoNome = (input.value || '').trim();
    if (!novoNome) {
        toast('Informe um nome válido para a equipe.', false);
        input.focus();
        return;
    }

    const fd = new FormData();
    fd.append('equipe_id', equipeId);
    fd.append('nome', novoNome);

    fetch('organograma_drag.php?ajax=renomear_equipe', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(j => {
            if (j.ok) {
                toast(j.msg, true);
                setTimeout(() => location.reload(), 400);
            } else {
                toast(j.msg || 'Erro ao renomear equipe.', false);
            }
        })
        .catch(() => toast('Erro de rede.', false));
}

function moverEquipeModal(equipeId) {
    const novoLiderId = parseInt(document.getElementById('select-lider-equipe').value || '0', 10);
    const fd = new FormData();
    fd.append('equipe_id', equipeId);

    const url = (novoLiderId === 0)
        ? 'organograma_drag.php?ajax=remover_equipe_lider'
        : 'organograma_drag.php?ajax=mover_equipe';

    if (novoLiderId > 0) {
        fd.append('lider_id', novoLiderId);
    }

    fetch(url, { method: 'POST', body: fd })
        .then(r => r.json())
        .then(j => {
            if (j.ok) {
                toast(j.msg, true);
                setTimeout(() => location.reload(), 400);
            } else {
                toast(j.msg || 'Erro ao atualizar liderança.', false);
            }
        })
        .catch(() => toast('Erro de rede.', false));
}

function excluirEquipe(equipeId, nome) {
    if (!PODE_EDITAR) { toast('Sem permissão para excluir.', false); return; }
    if (!confirm('EXCLUIR a equipe "' + nome + '"?\n\nOs membros NÃO serão apagados; ficarão em "Sem equipe".')) return;

    const fd = new FormData();
    fd.append('equipe_id', equipeId);

    fetch('organograma_drag.php?ajax=excluir_equipe', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(j => {
            if (j.ok) {
                toast(j.msg, true);
                setTimeout(() => location.reload(), 450);
            } else {
                toast(j.msg || 'Erro ao excluir equipe.', false);
            }
        })
        .catch(() => toast('Erro de rede.', false));
}

function abrirModalSemEquipe(liderId, nomeLider) {
    const lista = MEMBROS_SEM_EQ[liderId] || [];
    document.getElementById('modal-titulo').textContent = `📦 Sem equipe — ${nomeLider} (${lista.length})`;
    document.getElementById('modal-lista').innerHTML = montarHtmlMembros(lista, 0, 0, liderId);
    document.getElementById('modal-membros').classList.add('aberto');
}

function fecharModal() {
    document.getElementById('modal-membros').classList.remove('aberto');
}

function abrirModalCoord(e, liderId, coordAtualId, nomeLider) {
    e.stopPropagation();
    if (!PODE_EDITAR) { toast('Sem permissão para alterar.', false); return; }
    document.getElementById('mc-lider-id').value = liderId;
    document.getElementById('mc-coord-select').value = String(coordAtualId || 0);
    document.getElementById('modal-coord-titulo').textContent = `👔 Coordenador — ${nomeLider}`;
    document.getElementById('modal-coord').classList.add('aberto');
}

function fecharModalCoord() {
    document.getElementById('modal-coord').classList.remove('aberto');
}

function salvarCoordLideranca() {
    const liderId = parseInt(document.getElementById('mc-lider-id').value || '0', 10);
    const coordId = parseInt(document.getElementById('mc-coord-select').value || '0', 10);
    const fd = new FormData();
    fd.append('lider_id', liderId);

    const url = (coordId === 0)
        ? 'organograma_drag.php?ajax=remover_lideranca_coord'
        : 'organograma_drag.php?ajax=mover_lideranca';

    if (coordId > 0) {
        fd.append('coordenador_id', coordId);
    }

    fetch(url, { method: 'POST', body: fd })
        .then(r => r.json())
        .then(j => {
            if (j.ok) {
                toast(j.msg, true);
                setTimeout(() => location.reload(), 400);
            } else {
                toast(j.msg || 'Erro ao salvar coordenador.', false);
            }
        })
        .catch(() => toast('Erro de rede.', false));
}

function moverMembroModal(membroId, novaEquipeId, liderId) {
    const fd = new FormData();
    fd.append('membro_id', membroId);
    fd.append('equipe_id', novaEquipeId);
    fd.append('lider_id',  liderId);
    fetch('organograma_drag.php?ajax=mover_membro', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(j => {
            if (j.ok) {
                toast(j.msg, true);
                setTimeout(() => location.reload(), 400);
            } else {
                toast(j.msg || 'Erro ao mover membro.', false);
            }
        })
        .catch(() => toast('Erro de rede.', false));
}

function excluirCoordenador(e, coordId, nome) {
    e.stopPropagation();
    if (!PODE_EDITAR) { toast('Sem permissão para excluir.', false); return; }
    if (!confirm('EXCLUIR o coordenador "' + nome + '"?\n\nAs lideranças vinculadas a ele NÃO serão apagadas; ficarão em "Lideranças sem coordenador".')) return;

    const fd = new FormData();
    fd.append('coordenador_id', coordId);
    fetch('organograma_drag.php?ajax=excluir_coordenador', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(j => {
            if (j.ok) { toast(j.msg, true); setTimeout(() => location.reload(), 450); }
            else { toast(j.msg || 'Erro ao excluir.', false); }
        })
        .catch(() => toast('Erro de rede.', false));
}

function excluirLideranca(e, liderId, nome) {
    e.stopPropagation();
    if (!PODE_EDITAR) { toast('Sem permissão para excluir.', false); return; }
    if (!confirm('EXCLUIR a liderança "' + nome + '"?\n\nAs equipes vinculadas a ela NÃO serão apagadas; ficarão em "Equipes sem liderança" com seus membros preservados.')) return;

    const fd = new FormData();
    fd.append('lider_id', liderId);
    fetch('organograma_drag.php?ajax=excluir_lideranca', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(j => {
            if (j.ok) { toast(j.msg, true); setTimeout(() => location.reload(), 450); }
            else { toast(j.msg || 'Erro ao excluir liderança.', false); }
        })
        .catch(() => toast('Erro de rede.', false));
}

function removerLiderancaCoord(e, liderId, nome) {
    e.stopPropagation();
    if (!PODE_EDITAR) { toast('Sem permissão para alterar.', false); return; }
    if (!confirm('Remover a liderança "' + nome + '" deste coordenador?\n\nEla ficará em "Lideranças sem coordenador" e as seções dela serão desvinculadas.')) return;

    const fd = new FormData();
    fd.append('lider_id', liderId);
    fetch('organograma_drag.php?ajax=remover_lideranca_coord', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(j => {
            if (j.ok) { toast(j.msg, true); setTimeout(() => location.reload(), 450); }
            else { toast(j.msg || 'Erro ao remover.', false); }
        })
        .catch(() => toast('Erro de rede.', false));
}

function removerEquipeLider(e, equipeId, nome) {
    e.stopPropagation();
    if (!PODE_EDITAR) { toast('Sem permissão para alterar.', false); return; }
    if (!confirm('Remover a equipe "' + nome + '" desta liderança?\n\nEla ficará em "Equipes sem liderança" com seus membros preservados.')) return;

    const fd = new FormData();
    fd.append('equipe_id', equipeId);
    fetch('organograma_drag.php?ajax=remover_equipe_lider', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(j => {
            if (j.ok) { toast(j.msg, true); setTimeout(() => location.reload(), 450); }
            else { toast(j.msg || 'Erro ao remover.', false); }
        })
        .catch(() => toast('Erro de rede.', false));
}

// DRAG & DROP
document.addEventListener('dragstart', e => {
    if (!PODE_EDITAR) { e.preventDefault(); toast('Sem permissão para alterar.', false); return; }
    const alvo = e.target.closest('[data-drag]');
    if (!alvo) return;
    e.stopPropagation();

    dragData = {
        tipo: alvo.dataset.drag,
        equipeId: alvo.dataset.equipeId || 0,
        liderId:  alvo.dataset.liderId  || 0
    };
    alvo.classList.add('dragging');
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', JSON.stringify(dragData));
});

document.addEventListener('dragend', () => {
    document.querySelectorAll('.dragging').forEach(el => el.classList.remove('dragging'));
    limparDestaques();
    dragData = null;
});

document.addEventListener('dragover', e => {
    if (!dragData) return;
    let alvo = null, cls = 'drop-over';
    if (dragData.tipo === 'equipe') {
        alvo = e.target.closest('[data-drop="lideranca"]');
        cls = 'drop-over-lider';
    } else if (dragData.tipo === 'lideranca') {
        alvo = e.target.closest('[data-drop="coordenador"]');
        cls = 'drop-over';
    }
    if (!alvo) return;
    e.preventDefault();
    e.stopPropagation();
    limparDestaques();
    alvo.classList.add(cls);
});

document.addEventListener('drop', e => {
    if (!dragData) return;
    limparDestaques();

    let acao = '';
    const fd = new FormData();

    if (dragData.tipo === 'equipe') {
        const alvo = e.target.closest('[data-drop="lideranca"]');
        if (!alvo) return;
        e.preventDefault(); e.stopPropagation();
        acao = 'mover_equipe';
        fd.append('equipe_id', dragData.equipeId);
        fd.append('lider_id',  alvo.dataset.liderId);
    } else if (dragData.tipo === 'lideranca') {
        const alvo = e.target.closest('[data-drop="coordenador"]');
        if (!alvo) return;
        e.preventDefault(); e.stopPropagation();
        acao = 'mover_lideranca';
        fd.append('lider_id',       dragData.liderId);
        fd.append('coordenador_id', alvo.dataset.coordId);
    } else {
        return;
    }

    fetch('organograma_drag.php?ajax=' + acao, { method: 'POST', body: fd })
        .then(r => r.json())
        .then(j => {
            if (j.ok) { toast(j.msg, true); setTimeout(() => location.reload(), 450); }
            else { toast(j.msg || 'Erro ao salvar.', false); }
        })
        .catch(() => toast('Erro de rede.', false));
});
</script>
</body>
</html>