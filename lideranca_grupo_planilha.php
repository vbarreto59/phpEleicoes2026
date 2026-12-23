<?php
// ------------------------------------------------------------
// lideranca_grupo_planilha.php — Gestão Estilo Planilha (Excel)
// Adaptado para Equipes (Seções herdadas de equipe_secao)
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
$__u = usuarioLogado();

$__loginLower = mb_strtolower(trim((string)($__u['login'] ?? $__u['usuario'] ?? '')), 'UTF-8');
$__nomeLower  = mb_strtolower(trim((string)($__u['nome']  ?? '')), 'UTF-8');
$__perfil     = mb_strtolower(trim((string)($__u['perfil'] ?? 'consulta')), 'UTF-8');

$__loginsDono = ['barreto', 'vbarreto'];
$__nomesDono  = ['barreto', 'valter barreto'];

$__ehDono = in_array($__loginLower, $__loginsDono, true)
         || in_array($__nomeLower,  $__nomesDono,  true);

$__ehSuper      = ($__perfil === 'superadmin');
$__ehAdminNivel = ($__perfil === 'admin');
$__ehAdmin      = ($__ehSuper || $__ehAdminNivel || $__ehDono);

// ============================================================
// DETECÇÃO DE COLUNAS / TABELAS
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

$temTabMembros     = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_membros'")->fetchColumn();
$temTabEquipes     = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_equipes'")->fetchColumn();
$temTabEquipeSecao = (bool)$pdo->query("SHOW TABLES LIKE 'equipe_secao'")->fetchColumn();
$temColEquipe      = false;

if ($temTabMembros && $temTabEquipes) {
    foreach ($pdo->query("SHOW COLUMNS FROM lideranca_membros") as $c) {
        if ($c['Field'] === 'equipe_id') { $temColEquipe = true; break; }
    }
}
$usaEquipes = ($temTabEquipes && $temColEquipe);

function sqlFiltroCandVotos($aliasV, $aliasC, $colVotos, $temTipoVotavel, $temCargoPergunta) {
    $sql = "
        AND {$aliasV}.numero = {$aliasC}.numero_candidato
        AND {$aliasV}.ano = {$aliasC}.ano_campanha
        AND {$aliasV}.nomeCandidatoResp <> ''
    ";
    if ($temTipoVotavel) {
        $sql .= " AND {$aliasV}.cdTipoVotavel = 1 ";
    }
    if ($temCargoPergunta) {
        $sql .= "
            AND {$aliasV}.cargoPergunta = (
                SELECT v2.cargoPergunta FROM votos v2
                 WHERE v2.numero = {$aliasC}.numero_candidato
                   AND v2.ano = {$aliasC}.ano_campanha
                   AND v2.nomeCandidatoResp <> ''
                 GROUP BY v2.cargoPergunta
                 ORDER BY SUM(v2.`{$colVotos}`) DESC
                 LIMIT 1
            )
        ";
    }
    return $sql;
}

$liderId = (int)($_REQUEST['lider_id'] ?? 0);
if ($liderId <= 0) {
    die("Liderança não informada. Volte à listagem de lideranças e clique em Grupo.");
}

$stmt = $pdo->prepare("
    SELECT l.*,
           c.nome AS coordenador_nome,
           c.numero_candidato,
           c.ano_campanha
      FROM liderancas l
      INNER JOIN coordenadores c ON c.id = l.coordenador_id
     WHERE l.id = :lid
");
$stmt->execute([':lid' => $liderId]);
$lider = $stmt->fetch();

if (!$lider) {
    die("Liderança não encontrada.");
}

// ============================================================
// ENDPOINTS AJAX
// ============================================================
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!$temTabMembros) {
            throw new Exception('A tabela lideranca_membros não existe no banco.');
        }

        $acao = $_GET['ajax'];

        if ($acao === 'carregar') {
            $filtroCand = sqlFiltroCandVotos('v', 'c', $COL_VOTOS, $temTipoVotavel, $temCargoPergunta);

            // Lista de equipes desta liderança
            $equipes = [];
            if ($usaEquipes) {
                $stmtEq = $pdo->prepare("
                    SELECT id, nome, responsavel_membro_id, ativo
                      FROM lideranca_equipes
                     WHERE lider_id = :lid
                     ORDER BY nome
                ");
                $stmtEq->execute([':lid' => $liderId]);
                $equipes = $stmtEq->fetchAll();
            }

            // Seções EXCLUSIVAMENTE da liderança (tabela lider_secao)
            $stmtSec = $pdo->prepare("
                SELECT ls.numeroZona, ls.numeroSecao,
                       (SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
                          FROM votos v
                          JOIN coordenadores c ON c.id = :cid
                         WHERE v.numeroZona = ls.numeroZona
                           AND v.numeroSecao = ls.numeroSecao
                           $filtroCand
                       ) AS votos_urna
                  FROM lider_secao ls
                 WHERE ls.lider_id = :lid
                 ORDER BY ls.numeroZona, ls.numeroSecao
            ");
            $stmtSec->execute([
                ':cid' => (int)$lider['coordenador_id'],
                ':lid' => $liderId,
            ]);
            $secoesLider = $stmtSec->fetchAll();

            // Vínculos das equipes desta liderança com seções (equipe_secao)
            $vinculosEquipe = [];
            $secoesAtribuidasSet = [];
            if ($usaEquipes && $temTabEquipeSecao) {
                $stmtVE = $pdo->prepare("
                    SELECT es.equipe_id, es.numeroZona, es.numeroSecao
                      FROM equipe_secao es
                      INNER JOIN lideranca_equipes e ON e.id = es.equipe_id
                     WHERE e.lider_id = :lid
                     ORDER BY es.numeroZona, es.numeroSecao
                ");
                $stmtVE->execute([':lid' => $liderId]);
                $vinculosEquipe = $stmtVE->fetchAll();
                foreach ($vinculosEquipe as $ve) {
                    $secoesAtribuidasSet[$ve['numeroZona'] . '_' . $ve['numeroSecao']] = true;
                }
            }

            // Membros + dados da equipe + seções herdadas de equipe_secao
            if ($usaEquipes && $temTabEquipeSecao) {
                $sqlMembros = "
                    SELECT m.*,
                           e.nome AS equipe_nome,
                           (CASE WHEN e.responsavel_membro_id = m.id THEN 1 ELSE 0 END) AS eh_resp_equipe,
                           (SELECT COUNT(*)
                              FROM equipe_secao es
                             WHERE es.equipe_id = m.equipe_id) AS qtd_secoes,
                           (SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
                              FROM votos v
                              JOIN coordenadores c ON c.id = :cid
                             WHERE 1=1 $filtroCand
                               AND EXISTS (
                                   SELECT 1 FROM equipe_secao es
                                    WHERE es.equipe_id = m.equipe_id
                                      AND es.numeroZona = v.numeroZona
                                      AND es.numeroSecao = v.numeroSecao
                               )
                           ) AS votos_secoes_membro,
                           (SELECT GROUP_CONCAT(
                                       CONCAT('#Z', es.numeroZona, '-S', es.numeroSecao)
                                       ORDER BY es.numeroZona, es.numeroSecao
                                       SEPARATOR ', '
                                   )
                              FROM equipe_secao es
                             WHERE es.equipe_id = m.equipe_id
                           ) AS secoes_str
                      FROM lideranca_membros m
                      LEFT JOIN lideranca_equipes e ON e.id = m.equipe_id
                     WHERE m.lider_id = :lid
                     ORDER BY m.id ASC
                ";
                $stmt = $pdo->prepare($sqlMembros);
                $stmt->execute([
                    ':cid' => (int)$lider['coordenador_id'],
                    ':lid' => $liderId,
                ]);
                $membros = $stmt->fetchAll();
            } else {
                $selectEq = $usaEquipes
                    ? ", e.nome AS equipe_nome, (CASE WHEN e.responsavel_membro_id = m.id THEN 1 ELSE 0 END) AS eh_resp_equipe"
                    : ", NULL AS equipe_nome, 0 AS eh_resp_equipe";
                $joinEq = $usaEquipes
                    ? " LEFT JOIN lideranca_equipes e ON e.id = m.equipe_id "
                    : "";
                $sqlMembros = "
                    SELECT m.* $selectEq,
                           0 AS qtd_secoes,
                           0 AS votos_secoes_membro,
                           '' AS secoes_str
                      FROM lideranca_membros m
                      $joinEq
                     WHERE m.lider_id = :lid
                     ORDER BY m.id ASC
                ";
                $stmt = $pdo->prepare($sqlMembros);
                $stmt->execute([':lid' => $liderId]);
                $membros = $stmt->fetchAll();
            }

            // KPIs consolidados
            $totalSecoesLider = count($secoesLider);
            $secoesAtribuidas = 0;
            $votosUnicos      = 0;
            $votosSemEquipe   = 0;

            foreach ($secoesLider as $sl) {
                $k  = $sl['numeroZona'] . '_' . $sl['numeroSecao'];
                $vU = (int)$sl['votos_urna'];
                if (isset($secoesAtribuidasSet[$k])) {
                    $secoesAtribuidas++;
                    $votosUnicos += $vU;
                } else {
                    $votosSemEquipe += $vU;
                }
            }

            $totalMembrosAtivos = 0;
            $totalComEquipe     = 0;
            $expectativaGrupo   = 0;
            foreach ($membros as $mb) {
                if ((int)$mb['ativo'] === 1) {
                    $totalMembrosAtivos++;
                    $expectativaGrupo += (int)$mb['expectativa_votos'];
                    if ($usaEquipes && !empty($mb['equipe_id'])) {
                        $totalComEquipe++;
                    }
                }
            }

            echo json_encode([
                'ok'              => true,
                'usa_equipes'     => $usaEquipes,
                'equipes'         => $equipes,
                'membros'         => $membros,
                'vinculos_equipe' => $vinculosEquipe,
                'secoes_lider'    => $secoesLider,
                'stats'           => [
                    'membros_ativos'     => $totalMembrosAtivos,
                    'membros_total'      => count($membros),
                    'membros_com_equipe' => $totalComEquipe,
                    'membros_sem_equipe' => max(0, $totalMembrosAtivos - $totalComEquipe),
                    'total_equipes'      => count($equipes),
                    'secoes_lider'       => $totalSecoesLider,
                    'secoes_atribuidas'  => $secoesAtribuidas,
                    'secoes_sem_equipe'  => max(0, $totalSecoesLider - $secoesAtribuidas),
                    'expectativa_grupo'  => $expectativaGrupo,
                    'votos_unicos'       => $votosUnicos,
                    'votos_sem_equipe'   => $votosSemEquipe,
                ],
            ]);
            exit;
        }

        if ($acao === 'membro_salvar') {
            if (!$__ehAdmin) throw new Exception('Sem permissão para salvar.');

            $membroId = (int)($_POST['membro_id'] ?? 0);
            $equipeId = (int)($_POST['equipe_id'] ?? 0);
            $nome     = trim($_POST['nome'] ?? '');
            $apelido  = trim($_POST['apelido'] ?? '');
            $comunid  = trim($_POST['comunidade_bairro'] ?? '');
            $telefone = trim($_POST['telefone'] ?? '');
            $expect   = max(0, (int)($_POST['expectativa_votos'] ?? 0));
            $obs      = trim($_POST['observacoes'] ?? '');
            $ativo    = isset($_POST['ativo']) ? (int)$_POST['ativo'] : 1;

            if ($nome === '') throw new Exception('O nome é obrigatório.');

            $equipeVal = null;
            if ($usaEquipes && $equipeId > 0) {
                $stmtChkEq = $pdo->prepare("SELECT id FROM lideranca_equipes WHERE id = :eid AND lider_id = :lid");
                $stmtChkEq->execute([':eid' => $equipeId, ':lid' => $liderId]);
                if (!$stmtChkEq->fetchColumn()) {
                    throw new Exception('A equipe selecionada não pertence a esta liderança.');
                }
                $equipeVal = $equipeId;
            }

            // Proteção contra duplicidade no Back-end
            if ($membroId === 0) {
                $stmtDup = $pdo->prepare("
                    SELECT id FROM lideranca_membros
                     WHERE lider_id = :lid
                       AND LOWER(TRIM(nome)) = LOWER(:n)
                       AND COALESCE(NULLIF(TRIM(telefone), ''), '') = :tel
                       AND COALESCE(NULLIF(TRIM(apelido), ''), '') = :ap
                     LIMIT 1
                ");
                $stmtDup->execute([
                    ':lid' => $liderId,
                    ':n'   => $nome,
                    ':tel' => $telefone,
                    ':ap'  => $apelido,
                ]);
                $idExistente = (int)$stmtDup->fetchColumn();
                if ($idExistente > 0) {
                    $membroId = $idExistente;
                }
            }

            if ($membroId > 0) {
                if ($usaEquipes) {
                    $stmtAnt = $pdo->prepare("SELECT equipe_id FROM lideranca_membros WHERE id = :id AND lider_id = :lid");
                    $stmtAnt->execute([':id' => $membroId, ':lid' => $liderId]);
                    $eqAntiga = (int)$stmtAnt->fetchColumn();
                    if ($eqAntiga > 0 && $eqAntiga !== (int)$equipeVal) {
                        $pdo->prepare("
                            UPDATE lideranca_equipes
                               SET responsavel_membro_id = NULL
                             WHERE id = :eid AND responsavel_membro_id = :mid
                        ")->execute([':eid' => $eqAntiga, ':mid' => $membroId]);
                    }

                    $stmt = $pdo->prepare("
                        UPDATE lideranca_membros
                           SET equipe_id = :eid,
                               nome = :n,
                               apelido = :ap,
                               comunidade_bairro = :cb,
                               telefone = :tel,
                               expectativa_votos = :exp,
                               observacoes = :obs,
                               ativo = :at
                         WHERE id = :id AND lider_id = :lid
                    ");
                    $stmt->execute([
                        ':eid' => $equipeVal,
                        ':n'   => $nome,
                        ':ap'  => $apelido !== '' ? $apelido : null,
                        ':cb'  => $comunid !== '' ? $comunid : null,
                        ':tel' => $telefone !== '' ? $telefone : null,
                        ':exp' => $expect,
                        ':obs' => $obs !== '' ? $obs : null,
                        ':at'  => $ativo,
                        ':id'  => $membroId,
                        ':lid' => $liderId,
                    ]);
                } else {
                    $stmt = $pdo->prepare("
                        UPDATE lideranca_membros
                           SET nome = :n,
                               apelido = :ap,
                               comunidade_bairro = :cb,
                               telefone = :tel,
                               expectativa_votos = :exp,
                               observacoes = :obs,
                               ativo = :at
                         WHERE id = :id AND lider_id = :lid
                    ");
                    $stmt->execute([
                        ':n'   => $nome,
                        ':ap'  => $apelido !== '' ? $apelido : null,
                        ':cb'  => $comunid !== '' ? $comunid : null,
                        ':tel' => $telefone !== '' ? $telefone : null,
                        ':exp' => $expect,
                        ':obs' => $obs !== '' ? $obs : null,
                        ':at'  => $ativo,
                        ':id'  => $membroId,
                        ':lid' => $liderId,
                    ]);
                }
                echo json_encode(['ok' => true, 'membro_id' => $membroId, 'msg' => 'Salvo']);
            } else {
                if ($usaEquipes) {
                    $stmt = $pdo->prepare("
                        INSERT INTO lideranca_membros
                            (lider_id, equipe_id, nome, apelido, comunidade_bairro, telefone, expectativa_votos, observacoes, ativo)
                        VALUES
                            (:lid, :eid, :n, :ap, :cb, :tel, :exp, :obs, :at)
                    ");
                    $stmt->execute([
                        ':lid' => $liderId,
                        ':eid' => $equipeVal,
                        ':n'   => $nome,
                        ':ap'  => $apelido !== '' ? $apelido : null,
                        ':cb'  => $comunid !== '' ? $comunid : null,
                        ':tel' => $telefone !== '' ? $telefone : null,
                        ':exp' => $expect,
                        ':obs' => $obs !== '' ? $obs : null,
                        ':at'  => $ativo,
                    ]);
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO lideranca_membros
                            (lider_id, nome, apelido, comunidade_bairro, telefone, expectativa_votos, observacoes, ativo)
                        VALUES
                            (:lid, :n, :ap, :cb, :tel, :exp, :obs, :at)
                    ");
                    $stmt->execute([
                        ':lid' => $liderId,
                        ':n'   => $nome,
                        ':ap'  => $apelido !== '' ? $apelido : null,
                        ':cb'  => $comunid !== '' ? $comunid : null,
                        ':tel' => $telefone !== '' ? $telefone : null,
                        ':exp' => $expect,
                        ':obs' => $obs !== '' ? $obs : null,
                        ':at'  => $ativo,
                    ]);
                }
                echo json_encode(['ok' => true, 'membro_id' => (int)$pdo->lastInsertId(), 'msg' => 'Criado']);
            }
            exit;
        }

        if ($acao === 'membro_excluir') {
            if (!$__ehAdmin) throw new Exception('Sem permissão para excluir.');

            $membroId = (int)($_POST['membro_id'] ?? 0);
            if ($membroId <= 0) throw new Exception('Integrante inválido.');

            if ($usaEquipes) {
                $pdo->prepare("
                    UPDATE lideranca_equipes
                       SET responsavel_membro_id = NULL
                     WHERE responsavel_membro_id = :id AND lider_id = :lid
                ")->execute([':id' => $membroId, ':lid' => $liderId]);
            }

            $stmt = $pdo->prepare("DELETE FROM lideranca_membros WHERE id = :id AND lider_id = :lid");
            $stmt->execute([':id' => $membroId, ':lid' => $liderId]);
            echo json_encode(['ok' => true, 'msg' => 'Excluído']);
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
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Planilha do Grupo — <?= htmlspecialchars($lider['nome']) ?></title>
<style>
    * { box-sizing: border-box; }
    body {
        font-family: 'Segoe UI', Arial, sans-serif;
        margin: 16px;
        background: #f0f2f5;
        color: #222;
    }
    .topo-acoes {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 12px;
        flex-wrap: wrap;
        gap: 10px;
    }
    .link-voltar {
        color: #0069d9;
        text-decoration: none;
        font-weight: bold;
        font-size: 14px;
    }
    .link-voltar:hover { text-decoration: underline; }

    .cabecalho-lider {
        background: #fff;
        border-left: 5px solid #217346;
        border-radius: 6px;
        padding: 12px 18px;
        box-shadow: 0 1px 3px rgba(0,0,0,.08);
        margin-bottom: 14px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 12px;
    }
    .cabecalho-lider h1 {
        margin: 0 0 4px 0;
        font-size: 19px;
        color: #185c37;
    }
    .cabecalho-lider .meta-info {
        font-size: 13px;
        color: #555;
    }

    /* KPIs compactos */
    .kpis {
        display: flex;
        gap: 12px;
        flex-wrap: wrap;
        margin-bottom: 14px;
    }
    .kpi {
        background: #fff;
        border-radius: 6px;
        padding: 10px 16px;
        box-shadow: 0 1px 2px rgba(0,0,0,.08);
        min-width: 175px;
        flex: 1;
        border-left: 4px solid #217346;
    }
    .kpi.roxo { border-left-color: #6f42c1; }
    .kpi.roxo .valor { color: #59359a; }
    .kpi .rotulo { font-size: 11px; text-transform: uppercase; color: #666; font-weight: bold; }
    .kpi .valor  { font-size: 22px; font-weight: bold; color: #185c37; margin-top: 2px; }
    .kpi .mini   { font-size: 11px; color: #777; }

    /* ============================================================
       ESTILO PLANILHA EXCEL
       ============================================================ */
    .excel-wrapper {
        background: #fff;
        border: 1px solid #bfbfbf;
        border-radius: 4px;
        box-shadow: 0 2px 6px rgba(0,0,0,.08);
        overflow-x: auto;
        margin-bottom: 20px;
    }
    .excel-toolbar {
        background: #217346;
        color: #fff;
        padding: 8px 14px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        font-size: 13px;
        flex-wrap: wrap;
        gap: 10px;
    }
    .excel-toolbar .dicas {
        font-size: 12px;
        opacity: 0.92;
    }
    .excel-toolbar select {
        padding: 4px 8px;
        border-radius: 4px;
        border: 1px solid rgba(255,255,255,.4);
        font-size: 12.5px;
        color: #222;
        background: #fff;
    }
    .excel-toolbar kbd {
        background: rgba(255,255,255,0.2);
        padding: 1px 5px;
        border-radius: 3px;
        font-family: monospace;
    }

    table.sheet {
        border-collapse: collapse;
        width: 100%;
        table-layout: fixed;
        min-width: 1300px;
    }
    table.sheet thead th {
        background: #e6e6e6;
        color: #333;
        font-weight: 600;
        font-size: 12px;
        border: 1px solid #c6c6c6;
        padding: 6px 8px;
        text-align: left;
        user-select: none;
        position: sticky;
        top: 0;
        z-index: 2;
    }
    table.sheet thead th.col-num-header {
        text-align: center;
        background: #dcdcdc;
        width: 46px;
    }
    table.sheet tbody td {
        border: 1px solid #d4d4d4;
        padding: 0;
        height: 32px;
        vertical-align: middle;
        background: #fff;
        font-size: 13px;
    }
    table.sheet tbody td.row-index {
        background: #f3f3f3;
        color: #666;
        text-align: center;
        font-size: 11.5px;
        font-weight: 600;
        user-select: none;
    }
    table.sheet tbody tr.linha-nova td {
        background: #f7fcf9;
    }
    table.sheet tbody tr.linha-nova td.row-index {
        background: #dff0e6;
        color: #185c37;
        font-weight: bold;
    }

    /* Célula Editável */
    .cell-input, .cell-select {
        width: 100%;
        height: 31px;
        border: 2px solid transparent;
        background: transparent;
        padding: 0 7px;
        font-family: inherit;
        font-size: 13px;
        color: #111;
        outline: none;
        transition: border-color 0.1s;
    }
    .cell-select {
        font-size: 12px;
        padding: 0 4px;
        cursor: pointer;
    }
    .cell-input:focus, .cell-select:focus {
        border: 2px solid #217346;
        background: #fff;
        box-shadow: inset 0 0 0 1px #fff;
    }
    .cell-input.num {
        text-align: right;
        font-variant-numeric: tabular-nums;
    }
    .cell-input::placeholder {
        color: #9bb8a7;
        font-style: italic;
        font-size: 12px;
    }

    /* Células Somente Leitura */
    .cell-readonly {
        padding: 0 7px;
        font-size: 12.5px;
        color: #444;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .cell-readonly.num {
        text-align: right;
        font-weight: 600;
        color: #0c5460;
    }

    /* Rodapé de Totais */
    table.sheet tfoot td {
        background: #e9ecef;
        border: 1px solid #bfbfbf;
        padding: 6px 8px;
        font-weight: bold;
        font-size: 12.5px;
        color: #222;
    }

    /* Status de Salvamento */
    .status-cell {
        text-align: center;
        font-size: 11px;
        font-weight: bold;
        padding: 0 4px;
    }
    .st-ok    { color: #217346; }
    .st-save  { color: #d97706; }
    .st-err   { color: #dc3545; }

    /* Botões */
    .btn {
        display: inline-block;
        padding: 6px 12px;
        border-radius: 4px;
        border: none;
        cursor: pointer;
        text-decoration: none;
        font-size: 12.5px;
        font-weight: 600;
    }
    .btn-modo    { background: #6f42c1; color: #fff; } .btn-modo:hover { background: #59359a; }
    .btn-equipes { background: #fd7e14; color: #fff; } .btn-equipes:hover { background: #d96610; }
    .btn-del-mini {
        background: transparent;
        color: #dc3545;
        border: none;
        cursor: pointer;
        font-size: 14px;
        padding: 2px 6px;
        border-radius: 3px;
    }
    .btn-del-mini:hover { background: #fee2e2; }
    .btn-cancelar { background: #6c757d; color: #fff; }

    .badge-resp {
        display: inline-block;
        margin-left: 2px;
        font-size: 11px;
    }
    .secoes-info {
        display: inline-block;
        font-size: 11.5px;
        color: #185c37;
        background: #e8f5ee;
        border: 1px solid #b7dfc8;
        padding: 2px 6px;
        border-radius: 3px;
        max-width: 100%;
        overflow: hidden;
        text-overflow: ellipsis;
        vertical-align: middle;
    }
    .secoes-vazio {
        font-size: 11.5px;
        color: #999;
        font-style: italic;
    }
    .nota-rodape {
        background: #fff8e1;
        border-left: 4px solid #ffc107;
        padding: 10px 14px;
        border-radius: 4px;
        font-size: 12.5px;
        color: #6b5200;
    }
</style>
</head>
<body>

<div class="topo-acoes">
    <a href="cadastrar_liderancas.php?ano=<?= (int)$lider['ano_campanha'] ?>&candidato=<?= (int)$lider['numero_candidato'] ?>&coordenador=<?= (int)$lider['coordenador_id'] ?>" class="link-voltar">
        &larr; Voltar para Lideranças
    </a>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <?php if ($usaEquipes): ?>
        <a href="gerenciar_equipes.php?lider_id=<?= (int)$liderId ?>" class="btn btn-equipes">
            🧩 Gerenciar Equipes e Zonas/Seções
        </a>
        <?php endif; ?>
        <a href="lideranca_grupo.php?lider_id=<?= (int)$liderId ?>" class="btn btn-modo">
            📋 Alternar para Modo Formulário
        </a>
        <button type="button" class="btn btn-cancelar" onclick="window.close();">✖ Fechar</button>
    </div>
</div>

<div class="cabecalho-lider">
    <div>
        <h1>📊 Planilha do Grupo: <?= htmlspecialchars($lider['nome']) ?></h1>
        <div class="meta-info">
            <strong>Coordenador:</strong> <?= htmlspecialchars($lider['coordenador_nome']) ?> ·
            <strong>Campanha:</strong> <?= (int)$lider['ano_campanha'] ?> (Cand. Nº <?= (int)$lider['numero_candidato'] ?>)
        </div>
    </div>
    <div style="font-size:12.5px;color:#555;">
        👤 <strong><?= htmlspecialchars($__u['nome'] ?? '—') ?></strong>
    </div>
</div>

<!-- KPIs -->
<div class="kpis">
    <div class="kpi">
        <div class="rotulo">Integrantes Ativos</div>
        <div class="valor" id="kpi-membros">0</div>
        <div class="mini" id="kpi-membros-total">0 cadastrados</div>
    </div>
    <?php if ($usaEquipes): ?>
    <div class="kpi roxo">
        <div class="rotulo">Equipes</div>
        <div class="valor" id="kpi-equipes">0</div>
        <div class="mini" id="kpi-equipes-aloc">0 com equipe · 0 sem equipe</div>
    </div>
    <?php endif; ?>
    <div class="kpi">
        <div class="rotulo">Seções nas Equipes</div>
        <div class="valor" id="kpi-secoes">0 / 0</div>
        <div class="mini" id="kpi-secoes-detalhe">0 sem equipe atribuída</div>
    </div>
    <div class="kpi">
        <div class="rotulo">Expectativa (Meta)</div>
        <div class="valor" id="kpi-expectativa">0</div>
        <div class="mini">Soma das metas ativas</div>
    </div>
    <div class="kpi">
        <div class="rotulo">Votos Urnas (Únicos)</div>
        <div class="valor" id="kpi-votos-unicos">0</div>
        <div class="mini" id="kpi-votos-sem">0 votos sem equipe</div>
    </div>
</div>

<!-- PLANILHA EXCEL -->
<div class="excel-wrapper">
    <div class="excel-toolbar">
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <strong>Integrantes do Grupo (Edição Direta na Planilha)</strong>
            <?php if ($usaEquipes): ?>
            <label style="display:flex;align-items:center;gap:6px;font-size:12.5px;">
                Filtrar equipe:
                <select id="filtro-equipe">
                    <option value="todas">Todas as equipes</option>
                    <option value="0">— Sem equipe —</option>
                </select>
            </label>
            <?php endif; ?>
        </div>
        <div class="dicas">
            💡 Digite na linha verde <strong>(+)</strong> para criar novo · <kbd>Tab</kbd> próxima coluna · <kbd>Enter</kbd> salva e desce · <kbd>Esc</kbd> desfaz
        </div>
    </div>

    <table class="sheet" id="tabela-excel">
        <thead>
            <tr>
                <th class="col-num-header">#</th>
                <?php if ($usaEquipes): ?>
                <th style="width:155px;">Equipe</th>
                <?php endif; ?>
                <th style="width:205px;">Nome Completo *</th>
                <th style="width:115px;">Apelido</th>
                <th style="width:150px;">Comunidade / Bairro</th>
                <th style="width:120px;">Telefone</th>
                <th style="width:82px;text-align:right;">Meta Votos</th>
                <th style="width:155px;">Observações</th>
                <th style="width:52px;text-align:center;">Ativo</th>
                <th style="width:165px;">Seções da Equipe</th>
                <th style="width:82px;text-align:right;">Votos Urna</th>
                <th style="width:76px;text-align:center;">Ações</th>
            </tr>
        </thead>
        <tbody id="tbody-excel">
            <tr><td colspan="<?= $usaEquipes ? 12 : 11 ?>" style="padding:20px;text-align:center;color:#777;">Carregando planilha...</td></tr>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="<?= $usaEquipes ? 6 : 5 ?>" style="text-align:right;">TOTAIS (EXIBIDOS):</td>
                <td style="text-align:right;" id="foot-meta">0</td>
                <td colspan="2"></td>
                <td id="foot-secoes">0 únicas</td>
                <td style="text-align:right;" id="foot-votos">0</td>
                <td></td>
            </tr>
        </tfoot>
    </table>
</div>

<div class="nota-rodape">
    ℹ️ As <strong>seções</strong> e <strong>votos de urna</strong> exibidos acima são herdados automaticamente da <strong>Equipe</strong> do integrante.
    Para atribuir ou remover zonas/seções de uma equipe, clique em <strong>🧩 Gerenciar Equipes e Zonas/Seções</strong> no topo.
</div>

<script>
(function () {
    const LIDER_ID    = <?= (int)$liderId ?>;
    const PODE_EDITAR = <?= $__ehAdmin ? 'true' : 'false' ?>;
    const USA_EQUIPES = <?= $usaEquipes ? 'true' : 'false' ?>;
    const ENDPOINT    = 'lideranca_grupo_planilha.php?lider_id=' + LIDER_ID;

    let equipes        = [];
    let membros        = [];
    let vinculosEquipe = [];
    let secoesLiderMap = new Map();
    let filtroEquipe   = 'todas';

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, m => ({
            '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'
        }[m]));
    }
    function fmtNum(n) { return Number(n || 0).toLocaleString('pt-BR'); }

    async function apiGet(url) {
        const resp = await fetch(url);
        const text = await resp.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (e) {
            throw new Error('Resposta inválida do servidor: ' + text.substring(0, 200));
        }
        if (!resp.ok || !data.ok) throw new Error(data.msg || ('Erro HTTP ' + resp.status));
        return data;
    }

    async function apiPost(url, formData) {
        const resp = await fetch(url, { method: 'POST', body: formData });
        const text = await resp.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (e) {
            throw new Error('Resposta inválida do servidor: ' + text.substring(0, 200));
        }
        if (!resp.ok || !data.ok) throw new Error(data.msg || ('Erro HTTP ' + resp.status));
        return data;
    }

    function atualizarSelectFiltroEquipe() {
        if (!USA_EQUIPES) return;
        const sel = document.getElementById('filtro-equipe');
        if (!sel) return;
        const atual = sel.value || 'todas';
        let html = '<option value="todas">Todas as equipes</option>';
        html += '<option value="0">— Sem equipe —</option>';
        equipes.forEach(eq => {
            html += `<option value="${eq.id}">${esc(eq.nome)}</option>`;
        });
        sel.innerHTML = html;
        if ([...sel.options].some(o => o.value === atual)) {
            sel.value = atual;
            filtroEquipe = atual;
        } else {
            sel.value = 'todas';
            filtroEquipe = 'todas';
        }
    }

    function optionsEquipeHTML(selectedId) {
        let html = '<option value="0">— Sem equipe —</option>';
        equipes.forEach(eq => {
            const sel = (Number(eq.id) === Number(selectedId)) ? 'selected' : '';
            html += `<option value="${eq.id}" ${sel}>${esc(eq.nome)}</option>`;
        });
        return html;
    }

    function atualizarKpis(st) {
        document.getElementById('kpi-membros').textContent        = fmtNum(st.membros_ativos);
        document.getElementById('kpi-membros-total').textContent  = fmtNum(st.membros_total) + ' cadastrados';
        document.getElementById('kpi-secoes').textContent         = fmtNum(st.secoes_atribuidas) + ' de ' + fmtNum(st.secoes_lider);
        document.getElementById('kpi-secoes-detalhe').textContent = fmtNum(st.secoes_sem_equipe) + ' sem equipe atribuída';
        document.getElementById('kpi-expectativa').textContent    = fmtNum(st.expectativa_grupo);
        document.getElementById('kpi-votos-unicos').textContent   = fmtNum(st.votos_unicos);
        document.getElementById('kpi-votos-sem').textContent      = fmtNum(st.votos_sem_equipe) + ' votos sem equipe';

        if (USA_EQUIPES) {
            const elEq = document.getElementById('kpi-equipes');
            const elAl = document.getElementById('kpi-equipes-aloc');
            if (elEq) elEq.textContent = fmtNum(st.total_equipes);
            if (elAl) elAl.textContent = fmtNum(st.membros_com_equipe) + ' com equipe · ' + fmtNum(st.membros_sem_equipe) + ' sem equipe';
        }
    }

    // ============================================================
    // CARREGAR DADOS
    // ============================================================
    async function carregarTudo(focarNovaLinha = false) {
        const data = await apiGet(ENDPOINT + '&ajax=carregar');
        equipes        = data.equipes || [];
        membros        = data.membros || [];
        vinculosEquipe = data.vinculos_equipe || [];

        secoesLiderMap = new Map();
        (data.secoes_lider || []).forEach(s => {
            secoesLiderMap.set(s.numeroZona + '_' + s.numeroSecao, Number(s.votos_urna || 0));
        });

        atualizarSelectFiltroEquipe();
        atualizarKpis(data.stats || {});
        renderPlanilha();

        if (focarNovaLinha) {
            const inputNovo = document.querySelector('tr.linha-nova input[data-field="nome"]');
            if (inputNovo) inputNovo.focus();
        }
    }

    // ============================================================
    // RENDERIZAR LINHAS DA PLANILHA
    // ============================================================
    function criarLinhaHTML(m, rowIndex, isNova) {
        const id  = isNova ? 0 : Number(m.id);
        const ro  = PODE_EDITAR ? '' : 'readonly';
        const dis = PODE_EDITAR ? '' : 'disabled';
        const ativo = isNova ? true : (Number(m.ativo) === 1);
        const eqPadraoNova = (isNova && filtroEquipe !== 'todas' && filtroEquipe !== '0') ? Number(filtroEquipe) : 0;
        const eqVal = isNova ? eqPadraoNova : Number(m.equipe_id || 0);
        const starResp = (!isNova && Number(m.eh_resp_equipe) === 1)
            ? ' <span class="badge-resp" title="Responsável pela equipe">⭐</span>'
            : '';

        const colEquipe = USA_EQUIPES
            ? `<td>
                 <select class="cell-select" data-col="eq" data-field="equipe_id" data-orig="${eqVal}" ${dis}>
                   ${optionsEquipeHTML(eqVal)}
                 </select>
               </td>`
            : '';

        let secoesTxt = '<span class="secoes-vazio">—</span>';
        if (isNova) {
            secoesTxt = '<span class="secoes-vazio">Salve antes</span>';
        } else if (eqVal === 0) {
            secoesTxt = '<span class="secoes-vazio">Sem equipe</span>';
        } else if (Number(m.qtd_secoes) === 0) {
            secoesTxt = '<span class="secoes-vazio">Equipe sem seções</span>';
        } else {
            secoesTxt = `<span class="secoes-info" title="${esc(m.secoes_str || '')}">📍 ${Number(m.qtd_secoes)} · ${esc(m.secoes_str || '')}</span>`;
        }

        const votosTxt = (isNova || eqVal === 0) ? '—' : fmtNum(m.votos_secoes_membro);

        const acoesHtml = isNova
            ? `<span class="status-cell" id="st-0">+ Novo</span>`
            : `<span class="status-cell" id="st-${id}"></span>`
              + (PODE_EDITAR ? `<button type="button" class="btn-del-mini" data-acao="excluir" data-id="${id}" title="Excluir linha">🗑</button>` : '');

        return `
        <tr class="${isNova ? 'linha-nova' : ''}" data-id="${id}" data-row="${rowIndex}">
            <td class="row-index">${isNova ? '+' : (rowIndex + 1)}${starResp}</td>
            ${colEquipe}
            <td><input type="text" class="cell-input" data-col="0" data-field="nome" value="${esc(m.nome || '')}" data-orig="${esc(m.nome || '')}" placeholder="${isNova ? 'Digite o nome para adicionar...' : ''}" ${ro}></td>
            <td><input type="text" class="cell-input" data-col="1" data-field="apelido" value="${esc(m.apelido || '')}" data-orig="${esc(m.apelido || '')}" ${ro}></td>
            <td><input type="text" class="cell-input" data-col="2" data-field="comunidade_bairro" value="${esc(m.comunidade_bairro || '')}" data-orig="${esc(m.comunidade_bairro || '')}" ${ro}></td>
            <td><input type="text" class="cell-input" data-col="3" data-field="telefone" value="${esc(m.telefone || '')}" data-orig="${esc(m.telefone || '')}" ${ro}></td>
            <td><input type="number" class="cell-input num" data-col="4" data-field="expectativa_votos" min="0" value="${Number(m.expectativa_votos || 0)}" data-orig="${Number(m.expectativa_votos || 0)}" ${ro}></td>
            <td><input type="text" class="cell-input" data-col="5" data-field="observacoes" value="${esc(m.observacoes || '')}" data-orig="${esc(m.observacoes || '')}" ${ro}></td>
            <td style="text-align:center;"><input type="checkbox" data-col="6" data-field="ativo" ${ativo ? 'checked' : ''} ${dis}></td>
            <td class="cell-readonly">${secoesTxt}</td>
            <td class="cell-readonly num">${votosTxt}</td>
            <td style="text-align:center;white-space:nowrap;">${acoesHtml}</td>
        </tr>`;
    }

    function renderPlanilha() {
        const tbody = document.getElementById('tbody-excel');
        let lista = membros;

        if (USA_EQUIPES && filtroEquipe !== 'todas') {
            lista = membros.filter(m => String(Number(m.equipe_id || 0)) === String(filtroEquipe));
        }

        let html = '';
        let somaMeta = 0;
        const equipesExibidas = new Set();

        lista.forEach((m, idx) => {
            html += criarLinhaHTML(m, idx, false);
            if (Number(m.ativo) === 1) {
                somaMeta += Number(m.expectativa_votos || 0);
            }
            const eqId = Number(m.equipe_id || 0);
            if (eqId > 0) equipesExibidas.add(eqId);
        });

        // Soma seções e votos ÚNICOS das equipes exibidas (evita duplicidade)
        const secoesUnicasSet = new Set();
        let votosUnicosExibidos = 0;
        vinculosEquipe.forEach(ve => {
            if (!equipesExibidas.has(Number(ve.equipe_id))) return;
            const k = ve.numeroZona + '_' + ve.numeroSecao;
            if (!secoesUnicasSet.has(k)) {
                secoesUnicasSet.add(k);
                votosUnicosExibidos += (secoesLiderMap.get(k) || 0);
            }
        });

        if (PODE_EDITAR) {
            html += criarLinhaHTML({}, lista.length, true);
        }

        tbody.innerHTML = html;

        document.getElementById('foot-meta').textContent   = fmtNum(somaMeta);
        document.getElementById('foot-secoes').textContent = fmtNum(secoesUnicasSet.size) + ' única(s)';
        document.getElementById('foot-votos').textContent  = fmtNum(votosUnicosExibidos);
    }

    // ============================================================
    // SALVAMENTO AUTOMÁTICO DA LINHA (COM TRAVA ANTI-DUPLICIDADE)
    // ============================================================
    async function salvarLinha(tr, veioDoEnter = false) {
        if (!PODE_EDITAR) return;
        if (tr.dataset.salvando === '1') return;

        const id = Number(tr.getAttribute('data-id'));
        const isNova = (id === 0);
        const statusEl = document.getElementById('st-' + id);

        const getVal = (field) => {
            const el = tr.querySelector(`[data-field="${field}"]`);
            return el ? el.value.trim() : '';
        };
        const nome     = getVal('nome');
        const apelido  = getVal('apelido');
        const comunid  = getVal('comunidade_bairro');
        const telefone = getVal('telefone');
        const expect   = getVal('expectativa_votos') || '0';
        const obs      = getVal('observacoes');
        const eqSel    = tr.querySelector('[data-field="equipe_id"]');
        const eqVal    = eqSel ? eqSel.value : '0';
        const cbAtivo  = tr.querySelector('[data-field="ativo"]');

        if (isNova && nome === '') return;

        let mudou = false;
        tr.querySelectorAll('.cell-input, .cell-select').forEach(inp => {
            if (inp.value.trim() !== inp.getAttribute('data-orig')) mudou = true;
        });
        if (!isNova) {
            const mOrig = membros.find(x => Number(x.id) === id);
            if (mOrig && (cbAtivo.checked ? 1 : 0) !== Number(mOrig.ativo)) mudou = true;
        }
        if (!mudou) return;

        if (nome === '') {
            alert('O nome do integrante não pode ficar em branco.');
            const inpNome = tr.querySelector('[data-field="nome"]');
            inpNome.value = inpNome.getAttribute('data-orig');
            return;
        }

        const duplicado = membros.find(m =>
            Number(m.id) !== id &&
            (m.nome || '').trim().toLowerCase() === nome.toLowerCase() &&
            (m.telefone || '').trim() === telefone &&
            (m.apelido || '').trim().toLowerCase() === apelido.toLowerCase()
        );
        if (duplicado) {
            if (statusEl) {
                statusEl.textContent = '⚠️ Já existe';
                statusEl.className = 'status-cell st-err';
                setTimeout(() => { if (statusEl) statusEl.textContent = isNova ? '+ Novo' : ''; }, 2500);
            }
            if (isNova) {
                tr.querySelectorAll('.cell-input').forEach(inp => {
                    inp.value = inp.type === 'number' ? '0' : '';
                    inp.setAttribute('data-orig', inp.value);
                });
            }
            return;
        }

        const fd = new FormData();
        fd.append('lider_id', String(LIDER_ID));
        fd.append('membro_id', String(id));
        if (USA_EQUIPES) fd.append('equipe_id', String(eqVal));
        fd.append('nome', nome);
        fd.append('apelido', apelido);
        fd.append('comunidade_bairro', comunid);
        fd.append('telefone', telefone);
        fd.append('expectativa_votos', expect);
        fd.append('observacoes', obs);
        fd.append('ativo', cbAtivo.checked ? '1' : '0');

        tr.dataset.salvando = '1';
        if (statusEl) {
            statusEl.textContent = '⏳';
            statusEl.className = 'status-cell st-save';
        }

        try {
            const res = await apiPost(ENDPOINT + '&ajax=membro_salvar', fd);

            if (isNova) {
                tr.setAttribute('data-id', String(res.membro_id));
                tr.classList.remove('linha-nova');
                await carregarTudo(veioDoEnter);
            } else {
                const mudouEquipe = eqSel && (eqSel.value.trim() !== eqSel.getAttribute('data-orig'));
                if (mudouEquipe) {
                    // Se trocou a equipe, recarrega a tabela para atualizar Seções da Equipe e Votos Urna
                    await carregarTudo(false);
                } else {
                    tr.querySelectorAll('.cell-input, .cell-select').forEach(inp => {
                        inp.setAttribute('data-orig', inp.value.trim());
                    });
                    if (statusEl) {
                        statusEl.textContent = '✔';
                        statusEl.className = 'status-cell st-ok';
                        setTimeout(() => { if (statusEl) statusEl.textContent = ''; }, 2000);
                    }
                    const data = await apiGet(ENDPOINT + '&ajax=carregar');
                    equipes = data.equipes || [];
                    membros = data.membros || [];
                    atualizarKpis(data.stats || {});
                }
            }
        } catch (err) {
            if (statusEl) {
                statusEl.textContent = '✘';
                statusEl.className = 'status-cell st-err';
                statusEl.title = err.message;
            }
            alert('Erro ao salvar: ' + err.message);
        } finally {
            delete tr.dataset.salvando;
        }
    }

    // ============================================================
    // EVENTOS DE FILTRO, TECLADO E FOCO
    // ============================================================
    if (USA_EQUIPES) {
        const elFiltroEq = document.getElementById('filtro-equipe');
        if (elFiltroEq) {
            elFiltroEq.addEventListener('change', function () {
                filtroEquipe = this.value;
                renderPlanilha();
            });
        }
    }

    const tbodyExcel = document.getElementById('tbody-excel');

    tbodyExcel.addEventListener('focusout', function (e) {
        const inp = e.target.closest('.cell-input, .cell-select');
        if (!inp) return;
        const tr = inp.closest('tr');
        setTimeout(() => {
            const novoFoco = document.activeElement;
            const mesmaLinha = novoFoco && tr.contains(novoFoco);
            const isNova = Number(tr.getAttribute('data-id')) === 0;
            if (isNova && mesmaLinha) return;
            salvarLinha(tr, false);
        }, 120);
    });

    tbodyExcel.addEventListener('change', function (e) {
        if (e.target.matches('input[data-field="ativo"], select[data-field="equipe_id"]')) {
            const tr = e.target.closest('tr');
            if (Number(tr.getAttribute('data-id')) > 0) {
                salvarLinha(tr, false);
            }
        }
    });

    tbodyExcel.addEventListener('keydown', function (e) {
        const inp = e.target.closest('.cell-input');
        if (!inp) return;

        const tr  = inp.closest('tr');
        const col = Number(inp.getAttribute('data-col'));
        const row = Number(tr.getAttribute('data-row'));

        if (e.key === 'Escape') {
            inp.value = inp.getAttribute('data-orig');
            inp.blur();
            return;
        }

        if (e.key === 'Enter') {
            e.preventDefault();
            const isNova = Number(tr.getAttribute('data-id')) === 0;
            if (isNova) {
                salvarLinha(tr, true);
            } else {
                salvarLinha(tr, false);
                const proxLinha = tbodyExcel.querySelector(`tr[data-row="${row + 1}"]`);
                if (proxLinha) {
                    const proxInput = proxLinha.querySelector(`[data-col="${col}"]`);
                    if (proxInput) proxInput.focus();
                }
            }
        }
    });

    tbodyExcel.addEventListener('click', async function (e) {
        const btn = e.target.closest('button[data-acao="excluir"]');
        if (!btn) return;

        const id = Number(btn.getAttribute('data-id'));
        const m = membros.find(x => Number(x.id) === id);
        if (!m) return;
        if (!confirm(`Excluir "${m.nome}" do grupo?`)) return;
        const fd = new FormData();
        fd.append('lider_id', String(LIDER_ID));
        fd.append('membro_id', String(id));
        await apiPost(ENDPOINT + '&ajax=membro_excluir', fd);
        await carregarTudo();
    });

    carregarTudo(true);
})();
</script>
</body>
</html>