<?php
// ------------------------------------------------------------
// gerenciar_equipes.php
// CRUD independente para gestão de Equipes por Liderança
// Inclui: Responsável da Equipe + Atribuição de Zonas/Seções
// (carregadas exclusivamente da liderança) + Coluna Urnas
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
$__loginLower = mb_strtolower(trim((string)($__u['login'] ?? '')), 'UTF-8');
$__nomeLower  = mb_strtolower(trim((string)($__u['nome']  ?? '')), 'UTF-8');
$__perfil     = $__u['perfil'] ?? 'consulta';

$__loginsDono = ['barreto', 'vbarreto'];
$__nomesDono  = ['barreto', 'valter barreto'];
$__ehDono     = in_array($__loginLower, $__loginsDono, true)
             || in_array($__nomeLower,  $__nomesDono,  true);

$__ehSuper      = ($__perfil === 'superadmin');
$__ehAdminNivel = ($__perfil === 'admin');
$__ehAdmin      = ($__ehSuper || $__ehAdminNivel);
$isAdmin        = ($__ehAdmin && $__ehDono);

$__rotuloPerfil = function_exists('rotuloPerfil') ? rotuloPerfil($__perfil) : strtoupper($__perfil);
$__classePerfil = function_exists('classePerfil') ? classePerfil($__perfil) : ('perfil-' . $__perfil);

// ============================================================
// CHECAGEM DA ESTRUTURA
// ============================================================
$temTabEquipes = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_equipes'")->fetchColumn();
$temColEquipe  = false;
$temColOrigem  = false;
if ($temTabEquipes) {
    foreach ($pdo->query("SHOW COLUMNS FROM lideranca_membros") as $c) {
        if ($c['Field'] === 'equipe_id') $temColEquipe = true;
        if ($c['Field'] === 'origem')    $temColOrigem = true;
    }

    // Cria automaticamente a tabela equipe_secao se não existir
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS equipe_secao (
            equipe_id INT NOT NULL,
            numeroZona INT NOT NULL,
            numeroSecao INT NOT NULL,
            PRIMARY KEY (equipe_id, numeroZona, numeroSecao),
            KEY idx_zona_secao (numeroZona, numeroSecao),
            CONSTRAINT fk_equipe_secao_eq
                FOREIGN KEY (equipe_id) REFERENCES lideranca_equipes(id)
                ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

// ============================================================
// ENDPOINTS AJAX
// ============================================================
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!$temTabEquipes || !$temColEquipe) {
            throw new Exception('Tabela lideranca_equipes ou coluna equipe_id não encontrada. Rode o SQL primeiro.');
        }

        $acao = $_GET['ajax'];

        // Lista membros de uma liderança para o select de responsável
        if ($acao === 'membros_lider') {
            $liderId = (int)($_GET['lider_id'] ?? 0);
            if ($liderId <= 0) throw new Exception('Liderança inválida.');

            $stmt = $pdo->prepare("
                SELECT m.id, m.nome, m.telefone, m.equipe_id, e.nome AS equipe_nome
                  FROM lideranca_membros m
                  LEFT JOIN lideranca_equipes e ON e.id = m.equipe_id
                 WHERE m.lider_id = :lid AND m.ativo = 1
                 ORDER BY m.nome
            ");
            $stmt->execute([':lid' => $liderId]);
            echo json_encode(['ok' => true, 'membros' => $stmt->fetchAll()]);
            exit;
        }

        // Salvar / editar equipe
        if ($acao === 'equipe_salvar') {
            if (!$__ehAdmin) throw new Exception('Sem permissão para salvar.');

            $id        = (int)($_POST['id'] ?? 0);
            $liderId   = (int)($_POST['lider_id'] ?? 0);
            $nome      = trim($_POST['nome'] ?? '');
            $respId    = (int)($_POST['responsavel_membro_id'] ?? 0);
            $descricao = trim($_POST['descricao'] ?? '');
            $ativo     = isset($_POST['ativo']) ? (int)$_POST['ativo'] : 1;

            if ($liderId <= 0) throw new Exception('Selecione a liderança.');
            if ($nome === '')  throw new Exception('Informe o nome da equipe.');

            $respVal = null;
            if ($respId > 0) {
                $stmtChk = $pdo->prepare("SELECT id FROM lideranca_membros WHERE id = :m AND lider_id = :l");
                $stmtChk->execute([':m' => $respId, ':l' => $liderId]);
                if (!$stmtChk->fetchColumn()) {
                    throw new Exception('O responsável selecionado não pertence a esta liderança.');
                }
                $respVal = $respId;
            }

            if ($id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE lideranca_equipes
                       SET nome = :nome,
                           responsavel_membro_id = :resp,
                           descricao = :desc,
                           ativo = :ativo
                     WHERE id = :id AND lider_id = :lid
                ");
                $stmt->execute([
                    ':nome'  => $nome,
                    ':resp'  => $respVal,
                    ':desc'  => $descricao !== '' ? $descricao : null,
                    ':ativo' => $ativo,
                    ':id'    => $id,
                    ':lid'   => $liderId,
                ]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO lideranca_equipes (lider_id, nome, responsavel_membro_id, descricao, ativo)
                    VALUES (:lid, :nome, :resp, :desc, :ativo)
                ");
                $stmt->execute([
                    ':lid'   => $liderId,
                    ':nome'  => $nome,
                    ':resp'  => $respVal,
                    ':desc'  => $descricao !== '' ? $descricao : null,
                    ':ativo' => $ativo,
                ]);
                $id = (int)$pdo->lastInsertId();
            }

            if ($respVal !== null) {
                $pdo->prepare("UPDATE lideranca_membros SET equipe_id = :eid WHERE id = :mid AND lider_id = :lid")
                    ->execute([':eid' => $id, ':mid' => $respVal, ':lid' => $liderId]);
            }

            echo json_encode(['ok' => true, 'id' => $id, 'msg' => 'Equipe salva com sucesso.']);
            exit;
        }

        // Definir responsável direto no modal de membros
        if ($acao === 'equipe_definir_resp') {
            if (!$__ehAdmin) throw new Exception('Sem permissão.');

            $equipeId = (int)($_POST['equipe_id'] ?? 0);
            $membroId = (int)($_POST['membro_id'] ?? 0);
            if ($equipeId <= 0 || $membroId <= 0) throw new Exception('Dados inválidos.');

            $stmtChk = $pdo->prepare("
                SELECT id, nome FROM lideranca_membros
                 WHERE id = :mid AND equipe_id = :eid AND ativo = 1
                 LIMIT 1
            ");
            $stmtChk->execute([':mid' => $membroId, ':eid' => $equipeId]);
            $membro = $stmtChk->fetch();
            if (!$membro) {
                throw new Exception('Este membro não pertence a esta equipe.');
            }

            $pdo->prepare("UPDATE lideranca_equipes SET responsavel_membro_id = :mid WHERE id = :eid")
                ->execute([':mid' => $membroId, ':eid' => $equipeId]);

            echo json_encode([
                'ok'  => true,
                'msg' => $membro['nome'] . ' definido(a) como responsável pela equipe!'
            ]);
            exit;
        }

        // Excluir equipe
        if ($acao === 'equipe_excluir') {
            if (!$isAdmin) throw new Exception('Sem permissão para excluir.');
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception('ID inválido.');

            $pdo->prepare("DELETE FROM lideranca_equipes WHERE id = :id")->execute([':id' => $id]);
            echo json_encode(['ok' => true, 'msg' => 'Equipe excluída. Os membros ficaram sem equipe.']);
            exit;
        }

        // Carregar membros para o modal de popular equipe
        if ($acao === 'equipe_membros_split') {
            $equipeId = (int)($_GET['equipe_id'] ?? 0);
            if ($equipeId <= 0) throw new Exception('Equipe inválida.');

            $stmtEq = $pdo->prepare("SELECT id, lider_id, nome, responsavel_membro_id FROM lideranca_equipes WHERE id = :id");
            $stmtEq->execute([':id' => $equipeId]);
            $eq = $stmtEq->fetch();
            if (!$eq) throw new Exception('Equipe não encontrada.');

            $stmt = $pdo->prepare("
                SELECT m.id, m.nome, m.apelido, m.comunidade_bairro, m.telefone,
                       m.expectativa_votos, m.equipe_id,
                       e.nome AS equipe_atual_nome
                  FROM lideranca_membros m
                  LEFT JOIN lideranca_equipes e ON e.id = m.equipe_id
                 WHERE m.lider_id = :lid AND m.ativo = 1
                 ORDER BY m.nome
            ");
            $stmt->execute([':lid' => $eq['lider_id']]);
            $todos = $stmt->fetchAll();

            $naEquipe    = [];
            $disponiveis = [];
            foreach ($todos as $m) {
                if ((int)$m['equipe_id'] === $equipeId) {
                    $naEquipe[] = $m;
                } else {
                    $disponiveis[] = $m;
                }
            }

            echo json_encode([
                'ok'          => true,
                'equipe'      => $eq,
                'na_equipe'   => $naEquipe,
                'disponiveis' => $disponiveis,
            ]);
            exit;
        }

        // Criar novo membro direto na equipe
        if ($acao === 'membro_criar_na_equipe') {
            if (!$__ehAdmin) throw new Exception('Sem permissão para cadastrar membro.');

            $equipeId  = (int)($_POST['equipe_id'] ?? 0);
            $nome      = trim($_POST['nome'] ?? '');
            $apelido   = trim($_POST['apelido'] ?? '');
            $telefone  = trim($_POST['telefone'] ?? '');
            $bairro    = trim($_POST['comunidade_bairro'] ?? '');
            $expect    = (int)($_POST['expectativa_votos'] ?? 0);
            $ehResp    = !empty($_POST['definir_resp']);
            if ($expect < 0) $expect = 0;

            if ($equipeId <= 0) throw new Exception('Equipe inválida.');
            if ($nome === '')    throw new Exception('Informe o nome do membro.');

            $stmtEq = $pdo->prepare("SELECT lider_id FROM lideranca_equipes WHERE id = :id");
            $stmtEq->execute([':id' => $equipeId]);
            $liderId = (int)$stmtEq->fetchColumn();
            if ($liderId <= 0) throw new Exception('Equipe não encontrada.');

            $pdo->beginTransaction();

            $cols = ['lider_id', 'equipe_id', 'nome', 'apelido', 'telefone', 'comunidade_bairro', 'expectativa_votos', 'ativo'];
            $vals = [':lid', ':eid', ':nome', ':apelido', ':tel', ':bairro', ':exp', '1'];
            $pars = [
                ':lid'     => $liderId,
                ':eid'     => $equipeId,
                ':nome'    => $nome,
                ':apelido' => $apelido !== '' ? $apelido : null,
                ':tel'     => $telefone !== '' ? $telefone : null,
                ':bairro'  => $bairro !== '' ? $bairro : null,
                ':exp'     => $expect,
            ];

            if ($temColOrigem) {
                $cols[] = 'origem';
                $vals[] = ':origem';
                $pars[':origem'] = 'cadastro';
            }

            $sql = "INSERT INTO lideranca_membros (" . implode(', ', $cols) . ")
                    VALUES (" . implode(', ', $vals) . ")";
            $pdo->prepare($sql)->execute($pars);
            $novoId = (int)$pdo->lastInsertId();

            if ($ehResp) {
                $pdo->prepare("UPDATE lideranca_equipes SET responsavel_membro_id = :mid WHERE id = :eid")
                    ->execute([':mid' => $novoId, ':eid' => $equipeId]);
            }

            $pdo->commit();

            $msg = $ehResp
                ? 'Novo membro cadastrado e definido como responsável pela equipe!'
                : 'Novo membro cadastrado e incluído na equipe!';

            echo json_encode(['ok' => true, 'id' => $novoId, 'msg' => $msg]);
            exit;
        }

        // Adicionar membros em lote
        if ($acao === 'membros_adicionar_lote') {
            if (!$__ehAdmin) throw new Exception('Sem permissão.');
            $equipeId = (int)($_POST['equipe_id'] ?? 0);
            $ids      = json_decode($_POST['membros'] ?? '[]', true);
            if ($equipeId <= 0 || !is_array($ids) || !$ids) {
                throw new Exception('Dados inválidos.');
            }

            $stmtEq = $pdo->prepare("SELECT lider_id FROM lideranca_equipes WHERE id = :id");
            $stmtEq->execute([':id' => $equipeId]);
            $liderId = (int)$stmtEq->fetchColumn();
            if ($liderId <= 0) throw new Exception('Equipe não encontrada.');

            $pdo->beginTransaction();
            $stmtUpd = $pdo->prepare("
                UPDATE lideranca_membros
                   SET equipe_id = :eid
                 WHERE id = :mid AND lider_id = :lid
            ");
            $qtd = 0;
            foreach ($ids as $mid) {
                $mid = (int)$mid;
                if ($mid <= 0) continue;
                $stmtUpd->execute([':eid' => $equipeId, ':mid' => $mid, ':lid' => $liderId]);
                $qtd += $stmtUpd->rowCount();
            }
            $pdo->commit();

            echo json_encode(['ok' => true, 'msg' => "$qtd membro(s) vinculado(s) à equipe."]);
            exit;
        }

        // Remover membros em lote
        if ($acao === 'membros_remover_lote') {
            if (!$__ehAdmin) throw new Exception('Sem permissão.');
            $equipeId = (int)($_POST['equipe_id'] ?? 0);
            $ids      = json_decode($_POST['membros'] ?? '[]', true);
            if ($equipeId <= 0 || !is_array($ids) || !$ids) {
                throw new Exception('Dados inválidos.');
            }

            $pdo->beginTransaction();
            $stmtUpd = $pdo->prepare("
                UPDATE lideranca_membros
                   SET equipe_id = NULL
                 WHERE id = :mid AND equipe_id = :eid
            ");
            $qtd = 0;
            foreach ($ids as $mid) {
                $mid = (int)$mid;
                if ($mid <= 0) continue;
                $stmtUpd->execute([':mid' => $mid, ':eid' => $equipeId]);
                $qtd += $stmtUpd->rowCount();
            }
            $pdo->prepare("
                UPDATE lideranca_equipes e
                  LEFT JOIN lideranca_membros m ON m.id = e.responsavel_membro_id AND m.equipe_id = e.id
                   SET e.responsavel_membro_id = NULL
                 WHERE e.id = :eid AND e.responsavel_membro_id IS NOT NULL AND m.id IS NULL
            ")->execute([':eid' => $equipeId]);

            $pdo->commit();

            echo json_encode(['ok' => true, 'msg' => "$qtd membro(s) removido(s) da equipe."]);
            exit;
        }

        // ============================================================
        // ENDPOINTS AJAX: ZONAS E SEÇÕES DA EQUIPE
        // (Carregadas EXCLUSIVAMENTE da liderança: lider_secao)
        // ============================================================

        if ($acao === 'equipe_secoes_split') {
            $equipeId = (int)($_GET['equipe_id'] ?? 0);
            if ($equipeId <= 0) throw new Exception('Equipe inválida.');

            $stmtEq = $pdo->prepare("SELECT id, lider_id, nome FROM lideranca_equipes WHERE id = :id");
            $stmtEq->execute([':id' => $equipeId]);
            $eq = $stmtEq->fetch();
            if (!$eq) throw new Exception('Equipe não encontrada.');

            $liderId = (int)$eq['lider_id'];
            $temLiderSecao = (bool)$pdo->query("SHOW TABLES LIKE 'lider_secao'")->fetchColumn();
            if (!$temLiderSecao) {
                throw new Exception('Tabela lider_secao não encontrada no banco de dados.');
            }

            // Seções já atribuídas a esta equipe
            $stmtAt = $pdo->prepare("
                SELECT es.numeroZona, es.numeroSecao,
                       se.nomeMunicipio, se.bairro, se.nomeLocal
                  FROM equipe_secao es
                  LEFT JOIN secoes_enderecos se
                         ON se.numeroZona = es.numeroZona AND se.numeroSecao = es.numeroSecao
                 WHERE es.equipe_id = :eid
                 ORDER BY se.nomeMunicipio, es.numeroZona, es.numeroSecao
            ");
            $stmtAt->execute([':eid' => $equipeId]);
            $atribuidas = $stmtAt->fetchAll();

            $setAt = [];
            foreach ($atribuidas as $a) {
                $setAt[$a['numeroZona'] . '-' . $a['numeroSecao']] = true;
            }

            // Carrega EXCLUSIVAMENTE as zonas e seções da liderança (tabela lider_secao)
            $stmtDisp = $pdo->prepare("
                SELECT ls.numeroZona, ls.numeroSecao,
                       se.nomeMunicipio, se.bairro, se.nomeLocal
                  FROM lider_secao ls
                  LEFT JOIN secoes_enderecos se
                         ON se.numeroZona = ls.numeroZona AND se.numeroSecao = ls.numeroSecao
                 WHERE ls.lider_id = :lid
                 ORDER BY se.nomeMunicipio, ls.numeroZona, ls.numeroSecao
            ");
            $stmtDisp->execute([':lid' => $liderId]);
            $todasLider = $stmtDisp->fetchAll();

            $disponiveis = [];
            $zonasDisp = [];
            foreach ($todasLider as $s) {
                $k = $s['numeroZona'] . '-' . $s['numeroSecao'];
                if (!isset($setAt[$k])) {
                    $disponiveis[] = $s;
                    $zonasDisp[(int)$s['numeroZona']] = true;
                }
            }
            $zonasDisp = array_keys($zonasDisp);
            sort($zonasDisp, SORT_NUMERIC);

            echo json_encode([
                'ok'           => true,
                'equipe'       => $eq,
                'total_lider'  => count($todasLider),
                'atribuidas'   => $atribuidas,
                'disponiveis'  => $disponiveis,
                'zonas_disp'   => $zonasDisp,
            ]);
            exit;
        }

        // Atribuir seções em lote (ou zona inteira) para a equipe
        if ($acao === 'equipe_secoes_add') {
            if (!$__ehAdmin) throw new Exception('Sem permissão.');

            $equipeId = (int)($_POST['equipe_id'] ?? 0);
            $secoes   = json_decode($_POST['secoes'] ?? '[]', true);
            if ($equipeId <= 0 || !is_array($secoes) || !$secoes) {
                throw new Exception('Selecione ao menos uma seção.');
            }

            $pdo->beginTransaction();
            $stmtIns = $pdo->prepare("
                INSERT IGNORE INTO equipe_secao (equipe_id, numeroZona, numeroSecao)
                VALUES (:eid, :z, :s)
            ");
            $qtd = 0;
            foreach ($secoes as $item) {
                $z = (int)($item['zona'] ?? 0);
                $s = (int)($item['secao'] ?? 0);
                if ($z <= 0 || $s <= 0) continue;
                $stmtIns->execute([':eid' => $equipeId, ':z' => $z, ':s' => $s]);
                $qtd += $stmtIns->rowCount();
            }
            $pdo->commit();

            echo json_encode(['ok' => true, 'msg' => "$qtd seção(ões) atribuída(s) à equipe."]);
            exit;
        }

        // Remover seções em lote da equipe
        if ($acao === 'equipe_secoes_del') {
            if (!$__ehAdmin) throw new Exception('Sem permissão.');

            $equipeId = (int)($_POST['equipe_id'] ?? 0);
            $secoes   = json_decode($_POST['secoes'] ?? '[]', true);
            if ($equipeId <= 0 || !is_array($secoes) || !$secoes) {
                throw new Exception('Selecione ao menos uma seção.');
            }

            $pdo->beginTransaction();
            $stmtDel = $pdo->prepare("
                DELETE FROM equipe_secao
                 WHERE equipe_id = :eid AND numeroZona = :z AND numeroSecao = :s
            ");
            $qtd = 0;
            foreach ($secoes as $item) {
                $z = (int)($item['zona'] ?? 0);
                $s = (int)($item['secao'] ?? 0);
                if ($z <= 0 || $s <= 0) continue;
                $stmtDel->execute([':eid' => $equipeId, ':z' => $z, ':s' => $s]);
                $qtd += $stmtDel->rowCount();
            }
            $pdo->commit();

            echo json_encode(['ok' => true, 'msg' => "$qtd seção(ões) removida(s) da equipe."]);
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
// DADOS DA PÁGINA
// ============================================================
$filtroLider = (int)($_GET['lider_id'] ?? 0);

// Soma dos votos das seções atribuídas à equipe (tabela `votos`),
// filtrando pelo candidato (numero_candidato) e ano (ano_campanha) do coordenador da liderança
$subqueryUrnas = "(
    SELECT COALESCE(SUM(v.qtdVotos), 0)
      FROM equipe_secao es
     INNER JOIN votos v
             ON v.numeroZona = es.numeroZona
            AND v.numeroSecao = es.numeroSecao
     WHERE es.equipe_id = e.id
       AND (c.numero_candidato IS NULL OR v.numero = c.numero_candidato)
       AND (c.ano_campanha IS NULL OR v.ano = c.ano_campanha)
)";

$listaLiderancas = $pdo->query("
    SELECT l.id, l.nome, c.nome AS coordenador_nome
      FROM liderancas l
      INNER JOIN coordenadores c ON c.id = l.coordenador_id
     WHERE l.ativo = 1
     ORDER BY l.nome
")->fetchAll();

$equipes = [];
$totalMembrosLider = 0;
$totalComEquipe    = 0;
$totalSemEquipe    = 0;
$totalVotosEquipes = 0;

if ($temTabEquipes && $temColEquipe && $filtroLider > 0) {
    $stmt = $pdo->prepare("
        SELECT e.*,
               l.nome AS lider_nome,
               c.nome AS coordenador_nome,
               c.numero_candidato,
               c.ano_campanha,
               resp.nome AS responsavel_nome,
               resp.telefone AS responsavel_telefone,
               (SELECT COUNT(*) FROM lideranca_membros m WHERE m.equipe_id = e.id AND m.ativo = 1) AS qtd_membros,
               (SELECT COUNT(*) FROM equipe_secao es WHERE es.equipe_id = e.id) AS qtd_secoes,
               (SELECT COALESCE(SUM(m.expectativa_votos), 0) FROM lideranca_membros m WHERE m.equipe_id = e.id AND m.ativo = 1) AS soma_votos,
               {$subqueryUrnas} AS soma_urnas
          FROM lideranca_equipes e
          INNER JOIN liderancas l ON l.id = e.lider_id
          INNER JOIN coordenadores c ON c.id = l.coordenador_id
          LEFT JOIN lideranca_membros resp ON resp.id = e.responsavel_membro_id
         WHERE e.lider_id = :lid
         ORDER BY e.nome
    ");
    $stmt->execute([':lid' => $filtroLider]);
    $equipes = $stmt->fetchAll();

    $stmtTot = $pdo->prepare("SELECT COUNT(*) FROM lideranca_membros WHERE lider_id = :lid AND ativo = 1");
    $stmtTot->execute([':lid' => $filtroLider]);
    $totalMembrosLider = (int)$stmtTot->fetchColumn();

    $stmtCom = $pdo->prepare("SELECT COUNT(*) FROM lideranca_membros WHERE lider_id = :lid AND ativo = 1 AND equipe_id IS NOT NULL");
    $stmtCom->execute([':lid' => $filtroLider]);
    $totalComEquipe = (int)$stmtCom->fetchColumn();

    $totalSemEquipe = max(0, $totalMembrosLider - $totalComEquipe);
    foreach ($equipes as $eq) {
        $totalVotosEquipes += (int)$eq['soma_votos'];
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>Cad. Equipes</title>
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<style>
    body { font-family: Arial, sans-serif; margin: 20px; background:#f7f7f7; color:#333; }
    h1 { color:#333; margin-top:8px; }
    .link-voltar { display:inline-block; margin-bottom:12px; color:#0069d9; text-decoration:none; margin-right:15px; }
    .link-voltar:hover { text-decoration:underline; }

    .barra-usuario {
        background:#fff; padding:10px 16px; border-radius:6px;
        box-shadow:0 1px 3px rgba(0,0,0,.08);
        display:flex; align-items:center; gap:12px; flex-wrap:wrap;
        font-size:13.5px; margin-bottom:18px; border-left:5px solid #6c757d;
    }
    .barra-usuario.admin { border-left-color:#ffc107; }
    .barra-usuario.super { border-left-color:#dc3545; }
    .perfil-tag { font-size:10px; padding:2px 8px; border-radius:8px; font-weight:bold; background:#e6f0fa; color:#0069d9; }

    .form-filtros {
        background:#fff; padding:14px 20px; border-radius:8px;
        box-shadow:0 1px 3px rgba(0,0,0,.1); margin-bottom:20px;
        display:flex; flex-wrap:wrap; align-items:center; gap:12px;
    }
    .form-filtros label { font-weight:bold; font-size:14px; }

    .kpis { display:flex; gap:15px; flex-wrap:wrap; margin-bottom:20px; }
    .kpi { background:#fff; border-radius:8px; padding:15px 22px; box-shadow:0 1px 3px rgba(0,0,0,.1); min-width:160px; border-left:5px solid #0069d9; }
    .kpi .rotulo { font-size:11px; text-transform:uppercase; color:#666; letter-spacing:1px; }
    .kpi .valor  { font-size:26px; font-weight:bold; color:#0069d9; margin-top:4px; }
    .kpi.verde { border-left-color:#28a745; } .kpi.verde .valor { color:#28a745; }
    .kpi.laranja { border-left-color:#fd7e14; } .kpi.laranja .valor { color:#fd7e14; }
    .kpi.teal { border-left-color:#17a2b8; } .kpi.teal .valor { color:#17a2b8; }

    .aviso-selecione {
        background:#fff3cd; color:#856404; padding:18px; border-radius:8px;
        text-align:center; border-left:5px solid #ffc107; font-size:14px; margin-bottom:20px;
    }
    .aviso-erro {
        background:#fdecea; color:#a71d2a; padding:18px; border-radius:8px;
        border-left:5px solid #dc3545; font-size:14px; margin-bottom:20px;
    }

    table { border-collapse: collapse; width:100%; background:#fff; margin-bottom:15px; box-shadow:0 1px 3px rgba(0,0,0,.06); }
    th, td { border:1px solid #ddd; padding:9px 10px; text-align:left; vertical-align:middle; font-size:13px; }
    th { background:#0069d9; color:#fff; }
    tr:nth-child(even) { background:#f9f9f9; }
    tr:hover { background:#eef6ff; }
    .num { text-align:right; } .centro { text-align:center; }

    .btn { display:inline-block; padding:7px 12px; border-radius:4px; border:none; cursor:pointer; font-size:13px; text-decoration:none; }
    .btn-novo { background:#28a745; color:#fff; padding:9px 16px; font-weight:bold; }
    .btn-novo:hover { background:#1e7e34; }
    .btn-membros { background:#6f42c1; color:#fff; font-size:12px; padding:5px 10px; }
    .btn-membros:hover { background:#59359a; }
    .btn-secoes { background:#fd7e14; color:#fff; font-size:12px; padding:5px 10px; }
    .btn-secoes:hover { background:#d96610; }
    .btn-editar { background:#0069d9; color:#fff; font-size:12px; padding:5px 10px; }
    .btn-editar:hover { background:#0053b3; }
    .btn-excluir { background:#dc3545; color:#fff; font-size:12px; padding:5px 10px; }
    .btn-excluir:hover { background:#b02a37; }
    .btn-salvar { background:#28a745; color:#fff; padding:9px 18px; }
    .btn-cancelar { background:#6c757d; color:#fff; padding:9px 18px; }
    .btn-primary { background:#0069d9; color:#fff; padding:7px 12px; border:none; border-radius:4px; cursor:pointer; font-size:12px; }
    .btn-danger  { background:#dc3545; color:#fff; padding:7px 12px; border:none; border-radius:4px; cursor:pointer; font-size:12px; }

    .btn-tornar-resp {
        margin-left:auto; background:#fff3cd; color:#856404; border:1px solid #ffeeba;
        border-radius:10px; padding:2px 7px; font-size:10px; font-weight:bold;
        cursor:pointer; white-space:nowrap;
    }
    .btn-tornar-resp:hover { background:#ffc107; color:#212529; }

    .badge { display:inline-block; padding:2px 8px; border-radius:12px; font-size:11px; font-weight:bold; }
    .badge-ativo { background:#d4f5dd; color:#1c7a34; }
    .badge-inativo { background:#f0f0f0; color:#888; }
    .badge-outra { background:#fff3cd; color:#856404; font-size:10px; padding:1px 6px; border-radius:10px; margin-left:6px; }
    .badge-sem { background:#e9ecef; color:#495057; font-size:10px; padding:1px 6px; border-radius:10px; margin-left:6px; }
    .badge-zona { background:#e6f0fa; color:#0069d9; font-size:10px; padding:1px 6px; border-radius:10px; font-weight:bold; }
    .vazio { color:#999; font-style:italic; font-size:12px; }

    /* Modal */
    .modal-overlay { display:none; position:fixed; inset:0; background:rgba(0,0,0,.5); z-index:1000; align-items:center; justify-content:center; padding:16px; }
    .modal-overlay.aberto { display:flex; }
    .modal { background:#fff; border-radius:10px; max-width:560px; width:100%; max-height:94vh; overflow-y:auto; box-shadow:0 10px 30px rgba(0,0,0,.3); }
    .modal.modal-lg { max-width:1080px; }
    .modal-header { padding:12px 20px; border-bottom:1px solid #eee; display:flex; justify-content:space-between; align-items:center; }
    .modal-header h2 { margin:0; font-size:17px; color:#0069d9; }
    .modal-header .fechar { background:none; border:none; font-size:22px; cursor:pointer; color:#888; }
    .modal-body { padding:14px 20px; }
    .modal-footer { padding:10px 20px; border-top:1px solid #eee; text-align:right; background:#fafafa; }
    .campo { margin-bottom:12px; }
    .campo label { display:block; font-weight:bold; margin-bottom:4px; font-size:12.5px; }
    .campo input[type=text], .campo input[type=number], .campo select, .campo textarea { width:100%; padding:7px 9px; border:1px solid #ccc; border-radius:4px; font-size:13px; box-sizing:border-box; }
    .campo textarea { resize:vertical; min-height:60px; }

    /* Barra + Formulário rápido de novo membro */
    .topo-modal-membros {
        display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;
        background:#eef6ff; border-left:4px solid #0069d9; padding:8px 12px;
        border-radius:4px; font-size:12.5px; margin-bottom:10px;
    }
    .form-novo-membro {
        display:none; background:#f0fff4; border:1px solid #b7e4c7; border-left:4px solid #28a745;
        border-radius:6px; padding:10px 12px; margin-bottom:12px;
    }
    .form-novo-membro.aberto { display:block; }
    .form-novo-membro .grid-novo {
        display:grid; grid-template-columns:2fr 1fr 1fr 1.2fr 80px 100px auto; gap:8px; align-items:end;
    }
    .form-novo-membro label { display:block; font-size:11px; font-weight:bold; color:#1c7a34; margin-bottom:2px; }
    .form-novo-membro input[type=text], .form-novo-membro input[type=number] {
        width:100%; padding:6px 8px; border:1px solid #a3cfbb; border-radius:4px; font-size:12.5px; box-sizing:border-box;
    }
    .check-resp-inline {
        display:flex; align-items:center; gap:5px; height:31px; padding:0 6px;
        background:#fff8e1; border:1px solid #ffeeba; border-radius:4px;
        font-size:11px; font-weight:bold; color:#856404; cursor:pointer;
    }
    .check-resp-inline input { margin:0; cursor:pointer; }

    /* Split */
    .split { display:grid; grid-template-columns:1fr 1fr; gap:14px; min-height:360px; }
    .split .col { background:#fafafa; border:1px solid #e5e5e5; border-radius:6px; display:flex; flex-direction:column; }
    .split .col h3 { margin:0; padding:9px 12px; font-size:13px; color:#fff; border-radius:5px 5px 0 0; display:flex; align-items:center; gap:8px; }
    .split .col.disp h3 { background:#0069d9; }
    .split .col.atrib h3 { background:#28a745; }
    .split .col.sec-disp h3 { background:#fd7e14; }
    .split .col h3 .cont { background:rgba(255,255,255,.3); border-radius:10px; padding:1px 8px; font-size:11px; }
    .split .filtro { padding:7px; background:#fff; border-bottom:1px solid #e5e5e5; display:flex; gap:6px; align-items:center; flex-wrap:wrap; }
    .split .filtro input { flex:1; min-width:140px; padding:6px 8px; border:1px solid #ccc; border-radius:4px; font-size:12px; box-sizing:border-box; }
    .split .filtro select { padding:5px 6px; border:1px solid #ccc; border-radius:4px; font-size:12px; }
    .split .lista { flex:1; overflow:auto; padding:8px; max-height:310px; background:#fff; }
    .split .lista .item-membro {
        display:flex; align-items:center; gap:8px; padding:5px 6px; border-radius:4px; font-size:12.5px;
    }
    .split .lista .item-membro:hover { background:#eef6ff; }
    .split .lista .item-membro label { display:flex; align-items:center; gap:8px; cursor:pointer; flex:1; margin:0; }
    .split .acao { padding:9px; border-top:1px solid #e5e5e5; background:#fff; display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
    .split .acao .info-mini { font-size:11px; color:#666; margin-left:auto; }

    @media (max-width: 900px) {
        .form-novo-membro .grid-novo { grid-template-columns:1fr 1fr; }
        .split { grid-template-columns:1fr; }
    }
</style>
</head>
<body>

<a href="cadastrar_liderancas.php" class="link-voltar">&larr; Voltar para Lideranças</a>
<a href="index_card.php" class="link-voltar">🏠 Menu principal</a>

<div class="barra-usuario <?= $isAdmin ? ($__ehSuper ? 'super' : 'admin') : '' ?>">
    <span>👤 Olá, <strong><?= htmlspecialchars($__u['nome'] ?? '—') ?></strong></span>
    <span class="perfil-tag"><?= htmlspecialchars($__rotuloPerfil) ?></span>
</div>

<h1>🧩 Cadastro de Equipes das Lideranças</h1>

<?php if (!$temTabEquipes || !$temColEquipe): ?>
    <div class="aviso-erro">
        ⚠️ A tabela <code>lideranca_equipes</code> ou a coluna <code>lideranca_membros.equipe_id</code> ainda não existe no banco de dados. Rode o script SQL fornecido antes de usar esta página.
    </div>
<?php else: ?>

<form method="get" action="gerenciar_equipes.php" class="form-filtros">
    <label for="lider_id">Liderança:</label>
    <select name="lider_id" id="lider_id" style="min-width:340px;" onchange="this.form.submit()">
        <option value="0">— Selecione uma liderança —</option>
        <?php foreach ($listaLiderancas as $lid): ?>
            <option value="<?= (int)$lid['id'] ?>" <?= ((int)$lid['id'] === $filtroLider) ? 'selected' : '' ?>>
                <?= htmlspecialchars($lid['nome']) ?> (Coord: <?= htmlspecialchars($lid['coordenador_nome']) ?>)
            </option>
        <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-primary" style="padding:8px 14px;font-size:13px;">🔎 Carregar</button>
</form>

<?php if ($filtroLider <= 0): ?>
    <div class="aviso-selecione">
        ⚠️ Selecione uma <strong>liderança</strong> acima para visualizar, criar e popular as equipes.
    </div>
<?php else: ?>

    <div class="kpis">
        <div class="kpi">
            <div class="rotulo">Equipes</div>
            <div class="valor"><?= count($equipes) ?></div>
        </div>
        <div class="kpi verde">
            <div class="rotulo">Membros alocados</div>
            <div class="valor"><?= $totalComEquipe ?> <span style="font-size:14px;color:#666;">/ <?= $totalMembrosLider ?></span></div>
        </div>
        <div class="kpi laranja">
            <div class="rotulo">Sem equipe</div>
            <div class="valor"><?= $totalSemEquipe ?></div>
        </div>
        <div class="kpi teal">
            <div class="rotulo">Expectativa nas equipes</div>
            <div class="valor"><?= number_format($totalVotosEquipes, 0, ',', '.') ?></div>
        </div>
    </div>

    <?php if ($__ehAdmin): ?>
    <div style="margin-bottom:15px;">
        <button type="button" class="btn btn-novo" id="btn-nova-equipe">+ Nova Equipe</button>
    </div>
    <?php endif; ?>

    <table>
        <thead>
            <tr>
                <th style="width:40px;">#</th>
                <th>Nome da Equipe</th>
                <th>Responsável</th>
                <th class="centro" style="width:85px;">Membros</th>
                <th class="centro" style="width:80px;">Seções</th>
                <th class="num" style="width:110px;">Expectativa</th>
                <th class="num" style="width:110px;">Urnas</th>
                <th class="centro" style="width:65px;">Ativa</th>
                <th style="width:360px;">Ações</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$equipes): ?>
                <tr>
                    <td colspan="9" style="text-align:center;color:#999;padding:20px;">
                        Nenhuma equipe cadastrada para esta liderança. Clique em <strong>+ Nova Equipe</strong> para começar.
                    </td>
                </tr>
            <?php else: ?>
                <?php $i = 1; foreach ($equipes as $eq): ?>
                <tr>
                    <td><?= $i++ ?></td>
                    <td>
                        <strong><?= htmlspecialchars($eq['nome']) ?></strong>
                        <?php if (!empty($eq['descricao'])): ?>
                            <div style="font-size:11px;color:#666;"><?= htmlspecialchars($eq['descricao']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($eq['responsavel_nome'])): ?>
                            <strong><?= htmlspecialchars($eq['responsavel_nome']) ?></strong>
                            <?php if (!empty($eq['responsavel_telefone'])): ?>
                                <div style="font-size:11px;color:#666;">📞 <?= htmlspecialchars($eq['responsavel_telefone']) ?></div>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="vazio">Não definido</span>
                        <?php endif; ?>
                    </td>
                    <td class="centro"><strong><?= (int)$eq['qtd_membros'] ?></strong></td>
                    <td class="centro"><strong><?= (int)$eq['qtd_secoes'] ?></strong></td>
                    <td class="num"><?= number_format((int)$eq['soma_votos'], 0, ',', '.') ?></td>
                    <td class="num"><strong><?= number_format((int)$eq['soma_urnas'], 0, ',', '.') ?></strong></td>
                    <td class="centro">
                        <?= (int)$eq['ativo'] === 1
                            ? '<span class="badge badge-ativo">Sim</span>'
                            : '<span class="badge badge-inativo">Não</span>' ?>
                    </td>
                    <td>
                        <div style="display:flex;gap:5px;flex-wrap:wrap;">
                            <button type="button" class="btn btn-membros"
                                    data-id="<?= (int)$eq['id'] ?>"
                                    data-nome="<?= htmlspecialchars($eq['nome']) ?>">
                                👥 Membros (<?= (int)$eq['qtd_membros'] ?>)
                            </button>
                            <button type="button" class="btn btn-secoes"
                                    data-id="<?= (int)$eq['id'] ?>"
                                    data-nome="<?= htmlspecialchars($eq['nome']) ?>">
                                📋 Zonas/Seções (<?= (int)$eq['qtd_secoes'] ?>)
                            </button>
                            <?php if ($__ehAdmin): ?>
                                <button type="button" class="btn btn-editar" data-id="<?= (int)$eq['id'] ?>">Editar</button>
                            <?php endif; ?>
                            <?php if ($isAdmin): ?>
                                <button type="button" class="btn btn-excluir"
                                        data-id="<?= (int)$eq['id'] ?>"
                                        data-nome="<?= htmlspecialchars($eq['nome']) ?>">Excluir</button>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>

<?php endif; ?>
<?php endif; ?>

<!-- MODAL CRIAR / EDITAR EQUIPE -->
<div class="modal-overlay" id="modal-equipe">
    <div class="modal">
        <div class="modal-header">
            <h2 id="eq-titulo">Nova Equipe</h2>
            <button type="button" class="fechar" id="eq-fechar">&times;</button>
        </div>
        <form id="form-equipe">
            <input type="hidden" name="id" id="eq-id" value="0">
            <input type="hidden" name="lider_id" id="eq-lider-id" value="<?= (int)$filtroLider ?>">
            <div class="modal-body">
                <div class="campo">
                    <label for="eq-nome">Nome da Equipe *</label>
                    <input type="text" name="nome" id="eq-nome" required maxlength="100" placeholder="Ex: Equipe A, Equipe Centro...">
                </div>
                <div class="campo">
                    <label for="eq-resp">Responsável pela Equipe (opcional)</label>
                    <select name="responsavel_membro_id" id="eq-resp">
                        <option value="0">— Definir depois —</option>
                    </select>
                    <small style="color:#666;font-size:11px;">Ao selecionar um responsável, ele será automaticamente incluído nesta equipe.</small>
                </div>
                <div class="campo">
                    <label for="eq-desc">Descrição / Observações</label>
                    <textarea name="descricao" id="eq-desc"></textarea>
                </div>
                <div class="campo">
                    <label style="font-weight:normal;">
                        <input type="checkbox" name="ativo" id="eq-ativo" value="1" checked> Equipe ativa
                    </label>
                </div>
            </div>
            <div class="modal-footer">
                <span id="eq-msg" style="float:left;font-size:13px;"></span>
                <button type="button" class="btn btn-cancelar" id="eq-cancelar">Cancelar</button>
                <button type="submit" class="btn btn-salvar">Salvar</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL POPULAR / INCLUIR MEMBROS NA EQUIPE -->
<div class="modal-overlay" id="modal-membros">
    <div class="modal modal-lg">
        <div class="modal-header">
            <h2 id="mb-titulo">Membros da Equipe</h2>
            <button type="button" class="fechar" id="mb-fechar">&times;</button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="mb-equipe-id" value="0">

            <div class="topo-modal-membros">
                <span>
                    Cada membro participa de <strong>apenas uma equipe</strong>.
                    Membros já em outra equipe serão transferidos ao adicionar.
                </span>
                <?php if ($__ehAdmin): ?>
                <button type="button" class="btn btn-novo" id="btn-toggle-novo-membro" style="padding:6px 12px;font-size:12px;">
                    + Novo membro nesta equipe
                </button>
                <?php endif; ?>
            </div>

            <?php if ($__ehAdmin): ?>
            <form id="form-novo-membro" class="form-novo-membro">
                <div class="grid-novo">
                    <div>
                        <label for="nm-nome">Nome completo *</label>
                        <input type="text" id="nm-nome" name="nome" required maxlength="150" placeholder="Ex: João da Silva">
                    </div>
                    <div>
                        <label for="nm-apelido">Apelido</label>
                        <input type="text" id="nm-apelido" name="apelido" maxlength="80" placeholder="Opcional">
                    </div>
                    <div>
                        <label for="nm-telefone">Telefone</label>
                        <input type="text" id="nm-telefone" name="telefone" maxlength="20" placeholder="(81) 9...">
                    </div>
                    <div>
                        <label for="nm-bairro">Bairro / Comunidade</label>
                        <input type="text" id="nm-bairro" name="comunidade_bairro" maxlength="100" placeholder="Opcional">
                    </div>
                    <div>
                        <label for="nm-votos">Votos esp.</label>
                        <input type="number" id="nm-votos" name="expectativa_votos" min="0" value="0">
                    </div>
                    <label class="check-resp-inline" title="Definir este novo membro como responsável pela equipe">
                        <input type="checkbox" id="nm-resp" name="definir_resp" value="1"> ⭐ Resp.
                    </label>
                    <div style="display:flex;gap:4px;">
                        <button type="submit" class="btn btn-salvar" style="padding:6px 12px;font-size:12px;">Salvar</button>
                        <button type="button" class="btn btn-cancelar" id="btn-cancel-nm" style="padding:6px 8px;font-size:12px;">&times;</button>
                    </div>
                </div>
            </form>
            <?php endif; ?>

            <div class="split">
                <div class="col disp">
                    <h3>⚪ Disponíveis / Outras equipes <span class="cont" id="disp-total">0</span></h3>
                    <div class="filtro">
                        <input type="text" id="disp-filtro" placeholder="Filtrar por nome, apelido, bairro ou equipe atual...">
                    </div>
                    <div class="lista" id="lista-disp"></div>
                    <div class="acao">
                        <button type="button" class="btn-primary" id="btn-add-sel">→ Adicionar / Mover para equipe</button>
                        <span class="info-mini"><span id="disp-count">0</span> marcados</span>
                    </div>
                </div>
                <div class="col atrib">
                    <h3>🟢 Membros desta equipe <span class="cont" id="atr-total">0</span></h3>
                    <div class="filtro">
                        <input type="text" id="atr-filtro" placeholder="Filtrar por nome, apelido ou bairro...">
                    </div>
                    <div class="lista" id="lista-atr"></div>
                    <div class="acao">
                        <button type="button" class="btn-danger" id="btn-rem-sel">← Remover da equipe</button>
                        <span class="info-mini"><span id="atr-count">0</span> marcados</span>
                    </div>
                </div>
            </div>
            <div id="mb-msg" style="margin-top:10px;font-size:13px;"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-cancelar" id="mb-fechar-2">Fechar</button>
        </div>
    </div>
</div>

<!-- =================== MODAL ZONAS / SEÇÕES DA EQUIPE =================== -->
<div class="modal-overlay" id="modal-secoes-eq">
    <div class="modal modal-lg">
        <div class="modal-header">
            <h2 id="seq-titulo" style="color:#d96610;">📋 Zonas e Seções da Equipe</h2>
            <button type="button" class="fechar" id="seq-fechar">&times;</button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="seq-equipe-id" value="0">

            <div class="topo-modal-membros" style="background:#fff4e6;border-left-color:#fd7e14;">
                <span>
                    Atribua <strong>zonas inteiras</strong> ou <strong>seções específicas</strong> da liderança para esta equipe.
                    <small id="seq-origem-info" style="color:#8a6d00;margin-left:6px;"></small>
                </span>
            </div>

            <div class="split">
                <div class="col sec-disp">
                    <h3>🟠 Disponíveis da liderança <span class="cont" id="sdisp-total">0</span></h3>
                    <div class="filtro">
                        <select id="sdisp-zona">
                            <option value="">Todas zonas</option>
                        </select>
                        <button type="button" class="btn-primary" id="btn-atribuir-zona-inteira" style="background:#fd7e14;white-space:nowrap;">
                            + Zona inteira
                        </button>
                        <input type="text" id="sdisp-filtro" placeholder="Filtrar município, seção ou local...">
                    </div>
                    <div class="lista" id="lista-sdisp"></div>
                    <div class="acao">
                        <button type="button" class="btn-primary" id="btn-sec-add-sel" style="background:#fd7e14;">→ Atribuir marcadas</button>
                        <button type="button" class="btn-primary" id="btn-sec-add-visiveis" style="background:#0069d9;">⇒ Atribuir todas filtradas</button>
                        <span class="info-mini"><span id="sdisp-count">0</span></span>
                    </div>
                </div>
                <div class="col atrib">
                    <h3>🟢 Atribuídas a esta equipe <span class="cont" id="satr-total">0</span></h3>
                    <div class="filtro">
                        <input type="text" id="satr-filtro" placeholder="Filtrar zona, seção, município ou local...">
                    </div>
                    <div class="lista" id="lista-satr"></div>
                    <div class="acao">
                        <button type="button" class="btn-danger" id="btn-sec-rem-sel">← Remover marcadas</button>
                        <span class="info-mini"><span id="satr-count">0</span></span>
                    </div>
                </div>
            </div>
            <div id="seq-msg" style="margin-top:10px;font-size:13px;"></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-cancelar" id="seq-fechar-2">Fechar</button>
        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/i18n/pt-BR.js"></script>
<script>
const EQUIPES   = <?= json_encode($equipes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const LIDER_ID  = <?= (int)$filtroLider ?>;
const PODE_EDIT = <?= $__ehAdmin ? 'true' : 'false' ?>;
const PODE_DEL  = <?= $isAdmin ? 'true' : 'false' ?>;

function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

$(function () {
    $('#lider_id').select2({ language: 'pt-BR', width: '340px' });

    /* ---------- MODAL EQUIPE ---------- */
    const $mEq = $('#modal-equipe');

    function carregarResponsaveis(selecionadoId) {
        const $sel = $('#eq-resp');
        $sel.html('<option value="0">— Definir depois —</option>');
        if (!LIDER_ID) return;
        fetch('gerenciar_equipes.php?ajax=membros_lider&lider_id=' + LIDER_ID)
            .then(r => r.json())
            .then(j => {
                if (!j.ok) return;
                (j.membros || []).forEach(m => {
                    const extra = m.equipe_nome ? ' [' + m.equipe_nome + ']' : '';
                    const sel = (parseInt(m.id) === parseInt(selecionadoId)) ? 'selected' : '';
                    $sel.append('<option value="' + m.id + '" ' + sel + '>' + esc(m.nome + extra) + '</option>');
                });
            });
    }

    function abrirModalEquipe(id) {
        $('#form-equipe')[0].reset();
        $('#eq-id').val('0');
        $('#eq-msg').text('');
        if (id > 0) {
            const eq = EQUIPES.find(x => parseInt(x.id) === id);
            if (!eq) return;
            $('#eq-titulo').text('Editar Equipe');
            $('#eq-id').val(eq.id);
            $('#eq-nome').val(eq.nome);
            $('#eq-desc').val(eq.descricao || '');
            $('#eq-ativo').prop('checked', parseInt(eq.ativo) === 1);
            carregarResponsaveis(eq.responsavel_membro_id || 0);
        } else {
            $('#eq-titulo').text('Nova Equipe');
            carregarResponsaveis(0);
        }
        $mEq.addClass('aberto');
        setTimeout(() => $('#eq-nome').focus(), 100);
    }

    $('#btn-nova-equipe').on('click', () => abrirModalEquipe(0));
    $(document).on('click', '.btn-editar', function () {
        if (!PODE_EDIT) return;
        abrirModalEquipe(parseInt($(this).data('id')));
    });
    $('#eq-fechar, #eq-cancelar').on('click', () => $mEq.removeClass('aberto'));
    $mEq.on('click', function (e) { if (e.target === this) $mEq.removeClass('aberto'); });

    $('#form-equipe').on('submit', function (e) {
        e.preventDefault();
        $('#eq-msg').text('Salvando...').css('color', '#6c757d');
        fetch('gerenciar_equipes.php?ajax=equipe_salvar', { method: 'POST', body: new FormData(this) })
            .then(r => r.json())
            .then(j => {
                if (j.ok) {
                    $('#eq-msg').text('✔ ' + j.msg).css('color', '#28a745');
                    setTimeout(() => location.reload(), 500);
                } else {
                    $('#eq-msg').text('✘ ' + j.msg).css('color', '#dc3545');
                }
            })
            .catch(() => $('#eq-msg').text('✘ Erro de rede.').css('color', '#dc3545'));
    });

    $(document).on('click', '.btn-excluir', function () {
        if (!PODE_DEL) return;
        const id = parseInt($(this).data('id'));
        const nome = $(this).data('nome');
        if (!confirm('Excluir a equipe "' + nome + '"?\n\nOs membros NÃO serão excluídos; apenas ficarão sem equipe.')) return;
        const fd = new FormData();
        fd.append('id', id);
        fetch('gerenciar_equipes.php?ajax=equipe_excluir', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(j => j.ok ? location.reload() : alert('Erro: ' + j.msg))
            .catch(() => alert('Erro de rede.'));
    });

    /* ---------- MODAL MEMBROS ---------- */
    const $mMb = $('#modal-membros');
    const $formNM = $('#form-novo-membro');
    let dispList = [];
    let atrList  = [];
    let respAtual = 0;

    function renderDisp() {
        const f = ($('#disp-filtro').val() || '').toLowerCase().trim();
        const list = dispList.filter(m =>
            !f || (m.nome + ' ' + (m.apelido || '') + ' ' + (m.comunidade_bairro || '') + ' ' + (m.equipe_atual_nome || '')).toLowerCase().includes(f)
        );
        $('#disp-total').text(list.length);
        if (!list.length) {
            $('#lista-disp').html('<div style="padding:20px;text-align:center;color:#999;">Nenhum membro disponível.</div>');
        } else {
            let html = '';
            list.forEach(m => {
                const tag = m.equipe_atual_nome
                    ? '<span class="badge-outra">Em: ' + esc(m.equipe_atual_nome) + '</span>'
                    : '<span class="badge-sem">Sem equipe</span>';
                html += '<div class="item-membro">'
                     +    '<label>'
                     +      '<input type="checkbox" class="cb-disp" value="' + m.id + '">'
                     +      '<span><strong>' + esc(m.nome) + '</strong>'
                     +      (m.comunidade_bairro ? ' · ' + esc(m.comunidade_bairro) : '') + '</span>'
                     +    '</label>'
                     +    tag
                     +  '</div>';
            });
            $('#lista-disp').html(html);
        }
        $('#disp-count').text(0);
    }

    function renderAtr() {
        const f = ($('#atr-filtro').val() || '').toLowerCase().trim();
        const list = atrList.filter(m =>
            !f || (m.nome + ' ' + (m.apelido || '') + ' ' + (m.comunidade_bairro || '')).toLowerCase().includes(f)
        );
        $('#atr-total').text(list.length);
        if (!list.length) {
            $('#lista-atr').html('<div style="padding:20px;text-align:center;color:#999;">Nenhum membro nesta equipe.</div>');
        } else {
            let html = '';
            list.forEach(m => {
                const ehResp = (parseInt(m.id) === respAtual);
                let acaoResp = '';
                if (ehResp) {
                    acaoResp = '<span class="badge-ativo" style="margin-left:auto;font-size:10px;padding:2px 7px;border-radius:10px;white-space:nowrap;">⭐ Responsável</span>';
                } else if (PODE_EDIT) {
                    acaoResp = '<button type="button" class="btn-tornar-resp" data-mid="' + m.id + '" title="Definir como responsável pela equipe">⭐ Tornar resp.</button>';
                }
                html += '<div class="item-membro">'
                     +    '<label>'
                     +      '<input type="checkbox" class="cb-atr" value="' + m.id + '">'
                     +      '<span><strong>' + esc(m.nome) + '</strong>'
                     +      (m.comunidade_bairro ? ' · ' + esc(m.comunidade_bairro) : '') + '</span>'
                     +    '</label>'
                     +    acaoResp
                     +  '</div>';
            });
            $('#lista-atr').html(html);
        }
        $('#atr-count').text(0);
    }

    function carregarSplit(equipeId) {
        $('#lista-disp, #lista-atr').html('<div style="padding:20px;text-align:center;color:#999;">Carregando...</div>');
        fetch('gerenciar_equipes.php?ajax=equipe_membros_split&equipe_id=' + equipeId)
            .then(r => r.json())
            .then(j => {
                if (!j.ok) { $('#mb-msg').text('✘ ' + j.msg).css('color', '#dc3545'); return; }
                respAtual = parseInt(j.equipe.responsavel_membro_id || 0);
                dispList = j.disponiveis || [];
                atrList  = j.na_equipe || [];
                renderDisp();
                renderAtr();
            })
            .catch(() => $('#mb-msg').text('✘ Erro ao carregar membros.').css('color', '#dc3545'));
    }

    $(document).on('click', '.btn-membros', function () {
        const eid = parseInt($(this).data('id'));
        const nome = $(this).data('nome');
        $('#mb-equipe-id').val(eid);
        $('#mb-titulo').text('👥 Membros da Equipe — ' + nome);
        $('#disp-filtro').val('');
        $('#atr-filtro').val('');
        $('#mb-msg').text('');
        if ($formNM.length) { $formNM[0].reset(); $formNM.removeClass('aberto'); }
        $mMb.addClass('aberto');
        carregarSplit(eid);
    });

    $(document).on('click', '.btn-tornar-resp', function (e) {
        e.preventDefault();
        e.stopPropagation();
        if (!PODE_EDIT) return;
        const eid = parseInt($('#mb-equipe-id').val());
        const mid = parseInt($(this).data('mid'));
        const fd = new FormData();
        fd.append('equipe_id', eid);
        fd.append('membro_id', mid);
        $('#mb-msg').text('Atualizando responsável...').css('color', '#6c757d');

        fetch('gerenciar_equipes.php?ajax=equipe_definir_resp', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(j => {
                if (j.ok) {
                    $('#mb-msg').text('✔ ' + j.msg).css('color', '#28a745');
                    carregarSplit(eid);
                } else {
                    $('#mb-msg').text('✘ ' + j.msg).css('color', '#dc3545');
                }
            })
            .catch(() => $('#mb-msg').text('✘ Erro de rede.').css('color', '#dc3545'));
    });

    $('#btn-toggle-novo-membro').on('click', function () {
        $formNM.toggleClass('aberto');
        if ($formNM.hasClass('aberto')) setTimeout(() => $('#nm-nome').focus(), 50);
    });
    $('#btn-cancel-nm').on('click', function () {
        $formNM.removeClass('aberto');
        $formNM[0].reset();
    });

    $formNM.on('submit', function (e) {
        e.preventDefault();
        const eid = parseInt($('#mb-equipe-id').val());
        const fd = new FormData(this);
        fd.append('equipe_id', eid);
        $('#mb-msg').text('Cadastrando novo membro...').css('color', '#6c757d');

        fetch('gerenciar_equipes.php?ajax=membro_criar_na_equipe', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(j => {
                if (j.ok) {
                    $('#mb-msg').text('✔ ' + j.msg).css('color', '#28a745');
                    $formNM[0].reset();
                    $('#nm-votos').val('0');
                    $('#nm-nome').focus();
                    carregarSplit(eid);
                } else {
                    $('#mb-msg').text('✘ ' + j.msg).css('color', '#dc3545');
                }
            })
            .catch(() => $('#mb-msg').text('✘ Erro de rede.').css('color', '#dc3545'));
    });

    $('#mb-fechar, #mb-fechar-2').on('click', () => { $mMb.removeClass('aberto'); location.reload(); });
    $mMb.on('click', function (e) { if (e.target === this) { $mMb.removeClass('aberto'); location.reload(); } });

    $('#disp-filtro').on('input', renderDisp);
    $('#atr-filtro').on('input', renderAtr);
    $('#lista-disp').on('change', '.cb-disp', () => $('#disp-count').text($('.cb-disp:checked').length));
    $('#lista-atr').on('change', '.cb-atr', () => $('#atr-count').text($('.cb-atr:checked').length));

    $('#btn-add-sel').on('click', function () {
        const ids = $('.cb-disp:checked').map(function () { return parseInt(this.value); }).get();
        if (!ids.length) { $('#mb-msg').text('Marque ao menos um membro.').css('color', '#856404'); return; }
        const eid = parseInt($('#mb-equipe-id').val());
        const fd = new FormData();
        fd.append('equipe_id', eid);
        fd.append('membros', JSON.stringify(ids));
        fetch('gerenciar_equipes.php?ajax=membros_adicionar_lote', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(j => {
                if (j.ok) {
                    $('#mb-msg').text('✔ ' + j.msg).css('color', '#28a745');
                    carregarSplit(eid);
                } else {
                    $('#mb-msg').text('✘ ' + j.msg).css('color', '#dc3545');
                }
            });
    });

    $('#btn-rem-sel').on('click', function () {
        const ids = $('.cb-atr:checked').map(function () { return parseInt(this.value); }).get();
        if (!ids.length) { $('#mb-msg').text('Marque ao menos um membro.').css('color', '#856404'); return; }
        const eid = parseInt($('#mb-equipe-id').val());
        const fd = new FormData();
        fd.append('equipe_id', eid);
        fd.append('membros', JSON.stringify(ids));
        fetch('gerenciar_equipes.php?ajax=membros_remover_lote', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(j => {
                if (j.ok) {
                    $('#mb-msg').text('✔ ' + j.msg).css('color', '#28a745');
                    carregarSplit(eid);
                } else {
                    $('#mb-msg').text('✘ ' + j.msg).css('color', '#dc3545');
                }
            });
    });

    /* ---------- MODAL ZONAS / SEÇÕES ---------- */
    const $mSeq = $('#modal-secoes-eq');
    let sDispList = [];
    let sAtrList  = [];
    let sDispFiltrada = [];

    function filtrarSecoesDisp() {
        const z = $('#sdisp-zona').val();
        const f = ($('#sdisp-filtro').val() || '').toLowerCase().trim();
        sDispFiltrada = sDispList.filter(s => {
            if (z && String(s.numeroZona) !== String(z)) return false;
            if (!f) return true;
            const txt = ('zona ' + s.numeroZona + ' seção ' + s.numeroSecao + ' ' +
                         (s.nomeMunicipio || '') + ' ' + (s.bairro || '') + ' ' + (s.nomeLocal || '')).toLowerCase();
            return txt.includes(f);
        });
        $('#sdisp-total').text(sDispFiltrada.length);
        if (!sDispFiltrada.length) {
            $('#lista-sdisp').html('<div style="padding:20px;text-align:center;color:#999;">Nenhuma seção disponível.</div>');
        } else {
            let html = '';
            sDispFiltrada.forEach(s => {
                const local = [s.nomeMunicipio, s.bairro, s.nomeLocal].filter(Boolean).join(' · ');
                html += '<div class="item-membro">'
                     +    '<label>'
                     +      '<input type="checkbox" class="cb-sdisp" data-zona="' + s.numeroZona + '" data-secao="' + s.numeroSecao + '">'
                     +      '<span><span class="badge-zona">Z' + s.numeroZona + '</span> <strong>S' + s.numeroSecao + '</strong>'
                     +      (local ? ' — ' + esc(local) : '') + '</span>'
                     +    '</label>'
                     +  '</div>';
            });
            $('#lista-sdisp').html(html);
        }
        $('#sdisp-count').text(0);
    }

    function filtrarSecoesAtr() {
        const f = ($('#satr-filtro').val() || '').toLowerCase().trim();
        const list = sAtrList.filter(s => {
            if (!f) return true;
            const txt = ('zona ' + s.numeroZona + ' seção ' + s.numeroSecao + ' ' +
                         (s.nomeMunicipio || '') + ' ' + (s.bairro || '') + ' ' + (s.nomeLocal || '')).toLowerCase();
            return txt.includes(f);
        });
        $('#satr-total').text(list.length);
        if (!list.length) {
            $('#lista-satr').html('<div style="padding:20px;text-align:center;color:#999;">Nenhuma seção atribuída a esta equipe.</div>');
        } else {
            let html = '';
            list.forEach(s => {
                const local = [s.nomeMunicipio, s.bairro, s.nomeLocal].filter(Boolean).join(' · ');
                html += '<div class="item-membro">'
                     +    '<label>'
                     +      '<input type="checkbox" class="cb-satr" data-zona="' + s.numeroZona + '" data-secao="' + s.numeroSecao + '">'
                     +      '<span><span class="badge-zona">Z' + s.numeroZona + '</span> <strong>S' + s.numeroSecao + '</strong>'
                     +      (local ? ' — ' + esc(local) : '') + '</span>'
                     +    '</label>'
                     +  '</div>';
            });
            $('#lista-satr').html(html);
        }
        $('#satr-count').text(0);
    }

    function carregarSecoesEquipe(eid) {
        $('#lista-sdisp, #lista-satr').html('<div style="padding:20px;text-align:center;color:#999;">Carregando...</div>');
        fetch('gerenciar_equipes.php?ajax=equipe_secoes_split&equipe_id=' + eid)
            .then(r => r.json())
            .then(j => {
                if (!j.ok) { $('#seq-msg').text('✘ ' + j.msg).css('color', '#dc3545'); return; }
                sDispList = j.disponiveis || [];
                sAtrList  = j.atribuidas || [];
                const $selZ = $('#sdisp-zona');
                const zAtual = $selZ.val();
                $selZ.html('<option value="">Todas zonas</option>');
                (j.zonas_disp || []).forEach(z => {
                    $selZ.append('<option value="' + z + '">Zona ' + z + '</option>');
                });
                if (zAtual) $selZ.val(zAtual);
                $('#seq-origem-info').text(
                    j.total_lider === 0
                        ? '(Esta liderança ainda não possui zonas/seções vinculadas)'
                        : '(Carregadas exclusivamente da liderança)'
                );
                filtrarSecoesDisp();
                filtrarSecoesAtr();
            })
            .catch(() => $('#seq-msg').text('✘ Erro ao carregar seções.').css('color', '#dc3545'));
    }

    $(document).on('click', '.btn-secoes', function () {
        const eid = parseInt($(this).data('id'));
        const nome = $(this).data('nome');
        $('#seq-equipe-id').val(eid);
        $('#seq-titulo').text('📋 Zonas e Seções — ' + nome);
        $('#sdisp-filtro').val('');
        $('#satr-filtro').val('');
        $('#sdisp-zona').val('');
        $('#seq-msg').text('');
        $mSeq.addClass('aberto');
        carregarSecoesEquipe(eid);
    });

    $('#seq-fechar, #seq-fechar-2').on('click', () => { $mSeq.removeClass('aberto'); location.reload(); });
    $mSeq.on('click', function (e) { if (e.target === this) { $mSeq.removeClass('aberto'); location.reload(); } });

    $('#sdisp-zona, #sdisp-filtro').on('input change', filtrarSecoesDisp);
    $('#satr-filtro').on('input', filtrarSecoesAtr);
    $('#lista-sdisp').on('change', '.cb-sdisp', () => $('#sdisp-count').text($('.cb-sdisp:checked').length));
    $('#lista-satr').on('change', '.cb-satr', () => $('#satr-count').text($('.cb-satr:checked').length));

    function enviarSecoes(url, secoes) {
        const eid = parseInt($('#seq-equipe-id').val());
        const fd = new FormData();
        fd.append('equipe_id', eid);
        fd.append('secoes', JSON.stringify(secoes));
        $('#seq-msg').text('Processando...').css('color', '#6c757d');
        fetch(url, { method: 'POST', body: fd })
            .then(r => r.json())
            .then(j => {
                if (j.ok) {
                    $('#seq-msg').text('✔ ' + j.msg).css('color', '#28a745');
                    carregarSecoesEquipe(eid);
                } else {
                    $('#seq-msg').text('✘ ' + j.msg).css('color', '#dc3545');
                }
            })
            .catch(() => $('#seq-msg').text('✘ Erro de rede.').css('color', '#dc3545'));
    }

    // Atribuir uma zona inteira com 1 clique
    $('#btn-atribuir-zona-inteira').on('click', function () {
        const z = $('#sdisp-zona').val();
        if (!z) {
            $('#seq-msg').text('Selecione uma zona específica no menu ao lado primeiro.').css('color', '#856404');
            return;
        }
        const secoesDaZona = sDispList.filter(s => String(s.numeroZona) === String(z));
        if (!secoesDaZona.length) {
            $('#seq-msg').text('Não há seções disponíveis na Zona ' + z + '.').css('color', '#856404');
            return;
        }
        if (!confirm('Atribuir TODAS as ' + secoesDaZona.length + ' seções da Zona ' + z + ' para esta equipe?')) return;
        const list = secoesDaZona.map(s => ({ zona: parseInt(s.numeroZona), secao: parseInt(s.numeroSecao) }));
        enviarSecoes('gerenciar_equipes.php?ajax=equipe_secoes_add', list);
    });

    $('#btn-sec-add-sel').on('click', function () {
        const list = $('.cb-sdisp:checked').map(function () {
            return { zona: parseInt($(this).data('zona')), secao: parseInt($(this).data('secao')) };
        }).get();
        if (!list.length) { $('#seq-msg').text('Marque ao menos uma seção.').css('color', '#856404'); return; }
        enviarSecoes('gerenciar_equipes.php?ajax=equipe_secoes_add', list);
    });

    $('#btn-sec-add-visiveis').on('click', function () {
        if (!sDispFiltrada.length) { $('#seq-msg').text('Nenhuma seção visível para atribuir.').css('color', '#856404'); return; }
        if (!confirm('Atribuir todas as ' + sDispFiltrada.length + ' seções filtradas para esta equipe?')) return;
        const list = sDispFiltrada.map(s => ({ zona: parseInt(s.numeroZona), secao: parseInt(s.numeroSecao) }));
        enviarSecoes('gerenciar_equipes.php?ajax=equipe_secoes_add', list);
    });

    $('#btn-sec-rem-sel').on('click', function () {
        const list = $('.cb-satr:checked').map(function () {
            return { zona: parseInt($(this).data('zona')), secao: parseInt($(this).data('secao')) };
        }).get();
        if (!list.length) { $('#seq-msg').text('Marque ao menos uma seção para remover.').css('color', '#856404'); return; }
        enviarSecoes('gerenciar_equipes.php?ajax=equipe_secoes_del', list);
    });
});
</script>
</body>
</html>