<?php
// ------------------------------------------------------------
// lideranca_grupo_planilha.php — Gestão Estilo Planilha (Excel)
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

$__rotuloPerfil = function_exists('rotuloPerfil') ? rotuloPerfil($__perfil) : strtoupper($__perfil);
$__classePerfil = function_exists('classePerfil') ? classePerfil($__perfil) : ('perfil-' . $__perfil);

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

$temTabGrupo = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_membros'")->fetchColumn()
            && (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_membro_secao'")->fetchColumn();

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
        if (!$temTabGrupo) {
            throw new Exception('As tabelas lideranca_membros e lideranca_membro_secao não existem no banco.');
        }

        $acao = $_GET['ajax'];

        if ($acao === 'carregar') {
            $filtroCand = sqlFiltroCandVotos('v', 'c', $COL_VOTOS, $temTipoVotavel, $temCargoPergunta);

            $sqlSecLider = "
                SELECT ls.numeroZona, ls.numeroSecao,
                       se.nomeMunicipio, se.bairro, se.nomeLocal,
                       (SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
                          FROM votos v
                          JOIN coordenadores c ON c.id = :cid
                         WHERE v.numeroZona = ls.numeroZona
                           AND v.numeroSecao = ls.numeroSecao
                           $filtroCand
                       ) AS votos_urna,
                       (SELECT COUNT(*)
                          FROM lideranca_membro_secao lms
                         WHERE lms.lider_id = :lid1
                           AND lms.numeroZona = ls.numeroZona
                           AND lms.numeroSecao = ls.numeroSecao
                       ) AS qtd_membros_secao,
                       (SELECT GROUP_CONCAT(
                                   COALESCE(NULLIF(m.apelido, ''), m.nome)
                                   ORDER BY m.nome SEPARATOR ', '
                               )
                          FROM lideranca_membro_secao lms
                          JOIN lideranca_membros m ON m.id = lms.membro_id
                         WHERE lms.lider_id = :lid2
                           AND lms.numeroZona = ls.numeroZona
                           AND lms.numeroSecao = ls.numeroSecao
                       ) AS nomes_membros
                  FROM lider_secao ls
                  LEFT JOIN secoes_enderecos se
                         ON se.numeroZona = ls.numeroZona
                        AND se.numeroSecao = ls.numeroSecao
                 WHERE ls.lider_id = :lid3
                 ORDER BY se.nomeMunicipio, ls.numeroZona, ls.numeroSecao
            ";
            $stmt = $pdo->prepare($sqlSecLider);
            $stmt->execute([
                ':cid'  => (int)$lider['coordenador_id'],
                ':lid1' => $liderId,
                ':lid2' => $liderId,
                ':lid3' => $liderId,
            ]);
            $secoesLider = $stmt->fetchAll();

            $sqlMembros = "
                SELECT m.*,
                       (SELECT COUNT(*)
                          FROM lideranca_membro_secao lms
                         WHERE lms.membro_id = m.id) AS qtd_secoes,
                       (SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
                          FROM votos v
                          JOIN coordenadores c ON c.id = :cid
                         WHERE 1=1 $filtroCand
                           AND EXISTS (
                               SELECT 1 FROM lideranca_membro_secao lms
                                WHERE lms.membro_id = m.id
                                  AND lms.numeroZona = v.numeroZona
                                  AND lms.numeroSecao = v.numeroSecao
                           )
                       ) AS votos_secoes_membro,
                       (SELECT GROUP_CONCAT(
                                   CONCAT('#Z', lms.numeroZona, '-S', lms.numeroSecao)
                                   ORDER BY lms.numeroZona, lms.numeroSecao
                                   SEPARATOR ', '
                               )
                          FROM lideranca_membro_secao lms
                         WHERE lms.membro_id = m.id
                       ) AS secoes_str
                  FROM lideranca_membros m
                 WHERE m.lider_id = :lid
                 ORDER BY m.id ASC
            ";
            $stmt = $pdo->prepare($sqlMembros);
            $stmt->execute([
                ':cid' => (int)$lider['coordenador_id'],
                ':lid' => $liderId,
            ]);
            $membros = $stmt->fetchAll();

            $stmt = $pdo->prepare("
                SELECT membro_id, numeroZona, numeroSecao
                  FROM lideranca_membro_secao
                 WHERE lider_id = :lid
                 ORDER BY numeroZona, numeroSecao
            ");
            $stmt->execute([':lid' => $liderId]);
            $vinculos = $stmt->fetchAll();

            $totalSecoesLider     = count($secoesLider);
            $secoesDelegadasUnic  = 0;
            $secoesCompartilhadas = 0;
            $votosUnicosGrupo     = 0;
            $votosNaoDelegados    = 0;

            foreach ($secoesLider as $sl) {
                $qM = (int)$sl['qtd_membros_secao'];
                $vU = (int)$sl['votos_urna'];
                if ($qM > 0) {
                    $secoesDelegadasUnic++;
                    $votosUnicosGrupo += $vU;
                    if ($qM > 1) $secoesCompartilhadas++;
                } else {
                    $votosNaoDelegados += $vU;
                }
            }

            $totalMembrosAtivos = 0;
            $expectativaGrupo   = 0;
            foreach ($membros as $mb) {
                if ((int)$mb['ativo'] === 1) {
                    $totalMembrosAtivos++;
                    $expectativaGrupo += (int)$mb['expectativa_votos'];
                }
            }

            echo json_encode([
                'ok'           => true,
                'secoes_lider' => $secoesLider,
                'membros'      => $membros,
                'vinculos'     => $vinculos,
                'stats'        => [
                    'membros_ativos'        => $totalMembrosAtivos,
                    'membros_total'         => count($membros),
                    'secoes_lider'          => $totalSecoesLider,
                    'secoes_delegadas_unic' => $secoesDelegadasUnic,
                    'secoes_compartilhadas' => $secoesCompartilhadas,
                    'secoes_sem_delegado'   => max(0, $totalSecoesLider - $secoesDelegadasUnic),
                    'expectativa_grupo'     => $expectativaGrupo,
                    'votos_unicos_grupo'    => $votosUnicosGrupo,
                    'votos_nao_delegados'   => $votosNaoDelegados,
                ],
            ]);
            exit;
        }

        if ($acao === 'membro_salvar') {
            if (!$__ehAdmin) throw new Exception('Sem permissão para salvar.');

            $membroId = (int)($_POST['membro_id'] ?? 0);
            $nome     = trim($_POST['nome'] ?? '');
            $apelido  = trim($_POST['apelido'] ?? '');
            $comunid  = trim($_POST['comunidade_bairro'] ?? '');
            $telefone = trim($_POST['telefone'] ?? '');
            $expect   = max(0, (int)($_POST['expectativa_votos'] ?? 0));
            $obs      = trim($_POST['observacoes'] ?? '');
            $ativo    = isset($_POST['ativo']) ? (int)$_POST['ativo'] : 1;

            if ($nome === '') throw new Exception('O nome é obrigatório.');

            // Proteção contra duplicidade no Back-end:
            // Se vier como novo registro ($membroId === 0), verifica se já existe
            // integrante idêntico (mesmo nome, telefone e apelido) nesta liderança.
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
                echo json_encode(['ok' => true, 'membro_id' => $membroId, 'msg' => 'Salvo']);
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
                echo json_encode(['ok' => true, 'membro_id' => (int)$pdo->lastInsertId(), 'msg' => 'Criado']);
            }
            exit;
        }

        if ($acao === 'membro_excluir') {
            if (!$__ehAdmin) throw new Exception('Sem permissão para excluir.');

            $membroId = (int)($_POST['membro_id'] ?? 0);
            if ($membroId <= 0) throw new Exception('Integrante inválido.');

            $stmt = $pdo->prepare("DELETE FROM lideranca_membros WHERE id = :id AND lider_id = :lid");
            $stmt->execute([':id' => $membroId, ':lid' => $liderId]);
            echo json_encode(['ok' => true, 'msg' => 'Excluído']);
            exit;
        }

        if ($acao === 'secao_atribuir' || $acao === 'secao_remover') {
            if (!$__ehAdmin) throw new Exception('Sem permissão para alterar seções.');

            $membroId = (int)($_POST['membro_id'] ?? 0);
            $raw      = $_POST['secoes'] ?? '[]';
            $arr      = json_decode($raw, true);

            if ($membroId <= 0) throw new Exception('Integrante inválido.');

            $stmt = $pdo->prepare("SELECT 1 FROM lideranca_membros WHERE id = :m AND lider_id = :l");
            $stmt->execute([':m' => $membroId, ':l' => $liderId]);
            if (!$stmt->fetchColumn()) throw new Exception('Integrante não pertence a esta liderança.');

            $lista = [];
            if (is_array($arr)) {
                foreach ($arr as $it) {
                    $z = (int)($it['z'] ?? 0);
                    $s = (int)($it['s'] ?? 0);
                    if ($z > 0 && $s > 0) $lista[] = ['z' => $z, 's' => $s];
                }
            }
            if (!$lista) throw new Exception('Nenhuma seção selecionada.');

            $pdo->beginTransaction();
            $cnt = 0;

            if ($acao === 'secao_atribuir') {
                $stmtValida = $pdo->prepare("
                    SELECT 1 FROM lider_secao
                     WHERE lider_id = :l AND numeroZona = :z AND numeroSecao = :s LIMIT 1
                ");
                $stmtIns = $pdo->prepare("
                    INSERT IGNORE INTO lideranca_membro_secao (membro_id, lider_id, numeroZona, numeroSecao)
                    VALUES (:m, :l, :z, :s)
                ");
                foreach ($lista as $it) {
                    $stmtValida->execute([':l' => $liderId, ':z' => $it['z'], ':s' => $it['s']]);
                    if (!$stmtValida->fetchColumn()) continue;
                    $stmtIns->execute([':m' => $membroId, ':l' => $liderId, ':z' => $it['z'], ':s' => $it['s']]);
                    if ($stmtIns->rowCount() > 0) $cnt++;
                }
                $msg = "$cnt seção(ões) delegada(s) com sucesso.";
            } else {
                $stmtDel = $pdo->prepare("
                    DELETE FROM lideranca_membro_secao
                     WHERE membro_id = :m AND lider_id = :l AND numeroZona = :z AND numeroSecao = :s
                ");
                foreach ($lista as $it) {
                    $stmtDel->execute([':m' => $membroId, ':l' => $liderId, ':z' => $it['z'], ':s' => $it['s']]);
                    if ($stmtDel->rowCount() > 0) $cnt++;
                }
                $msg = "$cnt seção(ões) removida(s) deste integrante.";
            }

            $pdo->commit();
            echo json_encode(['ok' => true, 'qtd' => $cnt, 'msg' => $msg]);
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
        min-width: 190px;
        flex: 1;
        border-left: 4px solid #217346;
    }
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
        min-width: 1150px;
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
        width: 42px;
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
    table.sheet tbody tr.linha-ativa td {
        background: #edf7f1;
    }

    /* Célula Editável */
    .cell-input {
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
    .cell-input:focus {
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
    .btn-sec-mini {
        background: #e8f5ee;
        color: #185c37;
        border: 1px solid #b7dfc8;
        padding: 2px 7px;
        border-radius: 3px;
        font-size: 11.5px;
        cursor: pointer;
        font-weight: 600;
    }
    .btn-sec-mini:hover { background: #217346; color: #fff; }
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
    .btn-secoes   { background: #217346; color: #fff; }
    .btn-danger   { background: #dc3545; color: #fff; }

    /* Painel de Delegação de Seções */
    .card-box {
        background: #fff;
        border-radius: 6px;
        padding: 16px 18px;
        box-shadow: 0 1px 4px rgba(0,0,0,.08);
        margin-bottom: 20px;
    }
    .split { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
    .col { background: #fafafa; border: 1px solid #e0e0e0; border-radius: 6px; display: flex; flex-direction: column; }
    .col h3 { margin: 0; padding: 10px 14px; font-size: 13.5px; color: #fff; border-radius: 5px 5px 0 0; display: flex; align-items: center; gap: 8px; }
    .col h3 .cont { background: rgba(255,255,255,.3); border-radius: 10px; padding: 1px 8px; font-size: 11px; }
    .col.esq h3 { background: #217346; }
    .col.dir h3 { background: #0d9488; }
    .filtros-col { display: flex; gap: 8px; padding: 8px; background: #fff; border-bottom: 1px solid #e5e5e5; }
    .filtros-col input[type=text] { width: 100%; padding: 6px 8px; border: 1px solid #ccc; border-radius: 4px; font-size: 12.5px; }
    .filtros-col .input-zona { flex: 0 0 80px; }
    .lista { flex: 1; overflow-y: auto; padding: 6px; height: 340px; background: #fff; }
    .lista label { display: flex; align-items: flex-start; gap: 8px; padding: 6px 8px; border-radius: 4px; font-size: 12.5px; cursor: pointer; border-bottom: 1px solid #f2f2f2; }
    .lista label:hover { background: #edf7f1; }
    .lista .mun { color: #666; font-size: 11px; margin-left: auto; white-space: nowrap; }
    .acao { padding: 9px 12px; border-top: 1px solid #e5e5e5; background: #fff; display: flex; gap: 8px; align-items: center; }
    .acao .info-mini { font-size: 12px; color: #666; margin-left: auto; font-weight: bold; }
    .badge-compart { background: #fff3cd; color: #856404; padding: 1px 6px; border-radius: 8px; font-size: 11px; }
</style>
</head>
<body>

<div class="topo-acoes">
    <a href="cadastrar_liderancas.php?ano=<?= (int)$lider['ano_campanha'] ?>&candidato=<?= (int)$lider['numero_candidato'] ?>&coordenador=<?= (int)$lider['coordenador_id'] ?>" class="link-voltar">
        &larr; Voltar para Lideranças
    </a>
    <div style="display:flex;gap:8px;align-items:center;">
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
    <div class="kpi">
        <div class="rotulo">Seções Delegadas</div>
        <div class="valor" id="kpi-secoes">0 / 0</div>
        <div class="mini" id="kpi-secoes-detalhe">0 compartilhadas · 0 sem delegado</div>
    </div>
    <div class="kpi">
        <div class="rotulo">Expectativa (Meta)</div>
        <div class="valor" id="kpi-expectativa">0</div>
        <div class="mini">Soma das metas ativas</div>
    </div>
    <div class="kpi">
        <div class="rotulo">Votos Urnas (Únicos)</div>
        <div class="valor" id="kpi-votos-unicos">0</div>
        <div class="mini" id="kpi-votos-naodel">0 votos sem delegado</div>
    </div>
</div>

<!-- PLANILHA EXCEL -->
<div class="excel-wrapper">
    <div class="excel-toolbar">
        <strong>Integrantes do Grupo (Edição Direta na Planilha)</strong>
        <div class="dicas">
            💡 Digite na linha verde <strong>(+)</strong> para criar novo · <kbd>Tab</kbd> próxima coluna · <kbd>Enter</kbd> salva e desce · <kbd>Esc</kbd> desfaz
        </div>
    </div>

    <table class="sheet" id="tabela-excel">
        <thead>
            <tr>
                <th class="col-num-header">#</th>
                <th style="width:210px;">Nome Completo *</th>
                <th style="width:120px;">Apelido</th>
                <th style="width:160px;">Comunidade / Bairro</th>
                <th style="width:125px;">Telefone</th>
                <th style="width:85px;text-align:right;">Meta Votos</th>
                <th style="width:170px;">Observações</th>
                <th style="width:52px;text-align:center;">Ativo</th>
                <th style="width:140px;">Seções Delegadas</th>
                <th style="width:85px;text-align:right;">Votos Urna</th>
                <th style="width:105px;text-align:center;">Ações</th>
            </tr>
        </thead>
        <tbody id="tbody-excel">
            <tr><td colspan="11" style="padding:20px;text-align:center;color:#777;">Carregando planilha...</td></tr>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="5" style="text-align:right;">TOTAIS DO GRUPO:</td>
                <td style="text-align:right;" id="foot-meta">0</td>
                <td colspan="2"></td>
                <td id="foot-secoes">0 seções</td>
                <td style="text-align:right;" id="foot-votos">0</td>
                <td></td>
            </tr>
        </tfoot>
    </table>
</div>

<!-- PAINEL DE DELEGAÇÃO DE SEÇÕES -->
<div class="card-box" id="bloco-delegacao" style="display:none; border-top: 4px solid #217346;">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;border-bottom:1px solid #eee;padding-bottom:8px;">
        <h2 style="margin:0;font-size:16px;color:#185c37;">
            📍 Delegar Seções para: <span id="lbl-membro-selecionado" style="text-decoration:underline;">—</span>
        </h2>
        <button type="button" class="btn btn-cancelar" id="btn-fechar-delegacao">Fechar painel</button>
    </div>

    <div class="split">
        <div class="col esq">
            <h3>📋 Seções da Liderança <span class="cont" id="cnt-disp-total">0</span></h3>
            <div class="filtros-col">
                <input type="text" id="filtro-disp-zona" class="input-zona" placeholder="Zona">
                <input type="text" id="filtro-disp-texto" placeholder="Filtrar seção, escola, bairro...">
            </div>
            <div class="lista" id="lista-disp"></div>
            <div class="acao">
                <button type="button" class="btn btn-secoes" id="btn-delegar-sel">→ Delegar selecionadas</button>
                <span class="info-mini"><span id="cnt-disp-marcadas">0</span> marcadas</span>
            </div>
        </div>

        <div class="col dir">
            <h3>✅ Seções deste Integrante <span class="cont" id="cnt-atr-total">0</span></h3>
            <div class="filtros-col">
                <input type="text" id="filtro-atr-texto" placeholder="Filtrar seção, escola ou bairro...">
            </div>
            <div class="lista" id="lista-atr"></div>
            <div class="acao">
                <button type="button" class="btn btn-danger" id="btn-remover-sel">← Remover selecionadas</button>
                <span class="info-mini"><span id="cnt-atr-marcadas">0</span> marcadas</span>
            </div>
        </div>
    </div>
    <div id="msg-delegacao" style="margin-top:10px;font-size:13px;font-weight:bold;"></div>
</div>

<script>
(function () {
    const LIDER_ID    = <?= (int)$liderId ?>;
    const PODE_EDITAR = <?= $__ehAdmin ? 'true' : 'false' ?>;
    const ENDPOINT    = 'lideranca_grupo_planilha.php?lider_id=' + LIDER_ID;

    let secoesLider   = [];
    let membros       = [];
    let vinculos      = [];
    let membroAtivoId = 0;

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, m => ({
            '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'
        }[m]));
    }
    function fmtNum(n) { return Number(n || 0).toLocaleString('pt-BR'); }
    function fmtSecao(s) { return '#Z' + s.numeroZona + '-S' + s.numeroSecao; }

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

    // ============================================================
    // CARREGAR DADOS
    // ============================================================
    async function carregarTudo(focarNovaLinha = false) {
        const data = await apiGet(ENDPOINT + '&ajax=carregar');
        secoesLider = data.secoes_lider || [];
        membros     = data.membros || [];
        vinculos    = data.vinculos || [];

        const st = data.stats || {};
        document.getElementById('kpi-membros').textContent        = fmtNum(st.membros_ativos);
        document.getElementById('kpi-membros-total').textContent  = fmtNum(st.membros_total) + ' cadastrados';
        document.getElementById('kpi-secoes').textContent         = fmtNum(st.secoes_delegadas_unic) + ' de ' + fmtNum(st.secoes_lider);
        document.getElementById('kpi-secoes-detalhe').textContent = fmtNum(st.secoes_compartilhadas) + ' compartilhadas · ' + fmtNum(st.secoes_sem_delegado) + ' sem delegado';
        document.getElementById('kpi-expectativa').textContent    = fmtNum(st.expectativa_grupo);
        document.getElementById('kpi-votos-unicos').textContent   = fmtNum(st.votos_unicos_grupo);
        document.getElementById('kpi-votos-naodel').textContent   = fmtNum(st.votos_nao_delegados) + ' votos sem delegado';

        document.getElementById('foot-meta').textContent   = fmtNum(st.expectativa_grupo);
        document.getElementById('foot-secoes').textContent = fmtNum(st.secoes_delegadas_unic) + ' única(s)';
        document.getElementById('foot-votos').textContent  = fmtNum(st.votos_unicos_grupo);

        renderPlanilha();

        if (focarNovaLinha) {
            const inputNovo = document.querySelector('tr.linha-nova input[data-col="0"]');
            if (inputNovo) inputNovo.focus();
        }

        if (membroAtivoId > 0) {
            if (membros.find(m => Number(m.id) === membroAtivoId)) {
                renderPainelDelegacao(membroAtivoId);
            } else {
                membroAtivoId = 0;
                document.getElementById('bloco-delegacao').style.display = 'none';
            }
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

        const secoesTxt = isNova
            ? '<span style="color:#aaa;font-size:11.5px;">Salve antes</span>'
            : `<button type="button" class="btn-sec-mini" data-acao="secoes" data-id="${id}" title="${esc(m.secoes_str || 'Clique para delegar')}">
                 📍 ${Number(m.qtd_secoes)} ${m.secoes_str ? '· ' + esc(m.secoes_str) : 'seções'}
               </button>`;

        const votosTxt = isNova ? '—' : fmtNum(m.votos_secoes_membro);

        const acoesHtml = isNova
            ? `<span class="status-cell" id="st-0">+ Novo</span>`
            : `<span class="status-cell" id="st-${id}"></span>`
              + (PODE_EDITAR ? `<button type="button" class="btn-del-mini" data-acao="excluir" data-id="${id}" title="Excluir linha">🗑</button>` : '');

        return `
        <tr class="${isNova ? 'linha-nova' : ''} ${id === membroAtivoId ? 'linha-ativa' : ''}" data-id="${id}" data-row="${rowIndex}">
            <td class="row-index">${isNova ? '+' : (rowIndex + 1)}</td>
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
        let html = '';

        membros.forEach((m, idx) => {
            html += criarLinhaHTML(m, idx, false);
        });

        if (PODE_EDITAR) {
            html += criarLinhaHTML({}, membros.length, true);
        }

        tbody.innerHTML = html;
    }

    // ============================================================
    // SALVAMENTO AUTOMÁTICO DA LINHA (COM TRAVA ANTI-DUPLICIDADE)
    // ============================================================
    async function salvarLinha(tr, veioDoEnter = false) {
        if (!PODE_EDITAR) return;

        // 1. Trava de concorrência: impede que Enter e focusout disparem juntos
        if (tr.dataset.salvando === '1') return;

        const id = Number(tr.getAttribute('data-id'));
        const isNova = (id === 0);
        const statusEl = document.getElementById('st-' + id);

        const getVal = (field) => tr.querySelector(`[data-field="${field}"]`).value.trim();
        const nome     = getVal('nome');
        const apelido  = getVal('apelido');
        const comunid  = getVal('comunidade_bairro');
        const telefone = getVal('telefone');
        const expect   = getVal('expectativa_votos') || '0';
        const obs      = getVal('observacoes');
        const cbAtivo  = tr.querySelector('[data-field="ativo"]');

        // Linha nova ainda sem nome não salva
        if (isNova && nome === '') return;

        // Verifica se houve alteração real
        let mudou = false;
        tr.querySelectorAll('.cell-input').forEach(inp => {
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

        // 2. Checagem local de duplicidade (mesmo nome + telefone + apelido em outro ID)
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
        fd.append('nome', nome);
        fd.append('apelido', apelido);
        fd.append('comunidade_bairro', comunid);
        fd.append('telefone', telefone);
        fd.append('expectativa_votos', expect);
        fd.append('observacoes', obs);
        fd.append('ativo', cbAtivo.checked ? '1' : '0');

        // Ativa trava da linha
        tr.dataset.salvando = '1';
        if (statusEl) {
            statusEl.textContent = '⏳';
            statusEl.className = 'status-cell st-save';
        }

        try {
            const res = await apiPost(ENDPOINT + '&ajax=membro_salvar', fd);

            if (isNova) {
                // Converte imediatamente a linha nova em registro salvo antes de recarregar
                tr.setAttribute('data-id', String(res.membro_id));
                tr.classList.remove('linha-nova');
                await carregarTudo(veioDoEnter);
            } else {
                tr.querySelectorAll('.cell-input').forEach(inp => {
                    inp.setAttribute('data-orig', inp.value.trim());
                });
                if (statusEl) {
                    statusEl.textContent = '✔';
                    statusEl.className = 'status-cell st-ok';
                    setTimeout(() => { if (statusEl) statusEl.textContent = ''; }, 2000);
                }
                const data = await apiGet(ENDPOINT + '&ajax=carregar');
                membros = data.membros || [];
                const st = data.stats || {};
                document.getElementById('kpi-membros').textContent = fmtNum(st.membros_ativos);
                document.getElementById('kpi-membros-total').textContent = fmtNum(st.membros_total) + ' cadastrados';
                document.getElementById('kpi-expectativa').textContent = fmtNum(st.expectativa_grupo);
                document.getElementById('foot-meta').textContent = fmtNum(st.expectativa_grupo);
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
    // EVENTOS DE TECLADO E FOCO (NAVEGAÇÃO ESTILO EXCEL)
    // ============================================================
    const tbodyExcel = document.getElementById('tbody-excel');

    tbodyExcel.addEventListener('focusout', function (e) {
        const inp = e.target.closest('.cell-input');
        if (!inp) return;
        const tr = inp.closest('tr');
        setTimeout(() => {
            const novoFoco = document.activeElement;
            const mesmaLinha = novoFoco && tr.contains(novoFoco);
            const isNova = Number(tr.getAttribute('data-id')) === 0;
            // Na linha nova, aguarda sair da linha inteira para dar tempo de preencher outras colunas via Tab
            if (isNova && mesmaLinha) return;
            salvarLinha(tr, false);
        }, 120);
    });

    tbodyExcel.addEventListener('change', function (e) {
        if (e.target.matches('input[data-field="ativo"]')) {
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

    // Cliques nos botões da linha (📍 Seções e 🗑 Excluir)
    tbodyExcel.addEventListener('click', async function (e) {
        const btn = e.target.closest('button[data-acao]');
        if (!btn) return;

        const acao = btn.getAttribute('data-acao');
        const id   = Number(btn.getAttribute('data-id'));

        if (acao === 'secoes') {
            membroAtivoId = id;
            renderPlanilha();
            renderPainelDelegacao(id);
            document.getElementById('bloco-delegacao').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        if (acao === 'excluir') {
            const m = membros.find(x => Number(x.id) === id);
            if (!m) return;
            if (!confirm(`Excluir "${m.nome}" do grupo?`)) return;
            const fd = new FormData();
            fd.append('lider_id', String(LIDER_ID));
            fd.append('membro_id', String(id));
            await apiPost(ENDPOINT + '&ajax=membro_excluir', fd);
            if (membroAtivoId === id) {
                membroAtivoId = 0;
                document.getElementById('bloco-delegacao').style.display = 'none';
            }
            await carregarTudo();
        }
    });

    // ============================================================
    // PAINEL DE DELEGAÇÃO DE SEÇÕES
    // ============================================================
    function renderPainelDelegacao(mid) {
        const membro = membros.find(m => Number(m.id) === Number(mid));
        if (!membro) return;

        document.getElementById('bloco-delegacao').style.display = 'block';
        document.getElementById('lbl-membro-selecionado').textContent =
            membro.nome + (membro.comunidade_bairro ? ' (' + membro.comunidade_bairro + ')' : '');

        const minhasChaves = new Set(
            vinculos
                .filter(v => Number(v.membro_id) === Number(mid))
                .map(v => Number(v.numeroZona) + '_' + Number(v.numeroSecao))
        );

        const fZona  = document.getElementById('filtro-disp-zona').value.trim();
        const fTexto = document.getElementById('filtro-disp-texto').value.toLowerCase().trim();
        const fAtr   = document.getElementById('filtro-atr-texto').value.toLowerCase().trim();

        let disp = secoesLider.filter(s => !minhasChaves.has(Number(s.numeroZona) + '_' + Number(s.numeroSecao)));
        if (fZona) disp = disp.filter(s => String(s.numeroZona) === fZona);
        if (fTexto) {
            disp = disp.filter(s =>
                (s.numeroZona + ' ' + s.numeroSecao + ' ' + (s.nomeMunicipio || '') + ' ' + (s.bairro || '') + ' ' + (s.nomeLocal || '') + ' ' + (s.nomes_membros || ''))
                .toLowerCase().includes(fTexto)
            );
        }

        document.getElementById('cnt-disp-total').textContent = disp.length;
        const elDisp = document.getElementById('lista-disp');
        elDisp.innerHTML = !disp.length
            ? '<div style="padding:20px;text-align:center;color:#999;">Nenhuma seção disponível.</div>'
            : disp.map(s => {
                const local = [s.nomeLocal, s.bairro].filter(Boolean).join(' / ');
                const alerta = Number(s.qtd_membros_secao) > 0
                    ? `<div><span class="badge-compart">⚠️ Já delegada para: ${esc(s.nomes_membros)}</span></div>` : '';
                return `<label>
                    <input type="checkbox" class="cb-disp" value="${s.numeroZona}:${s.numeroSecao}">
                    <div><strong>${fmtSecao(s)}</strong>${local ? ' · ' + esc(local) : ''} <span style="color:#0c5460;font-size:11px;">(${fmtNum(s.votos_urna)} votos)</span>${alerta}</div>
                    <span class="mun">${esc(s.nomeMunicipio || '')}</span>
                </label>`;
            }).join('');
        document.getElementById('cnt-disp-marcadas').textContent = '0';

        let atr = secoesLider.filter(s => minhasChaves.has(Number(s.numeroZona) + '_' + Number(s.numeroSecao)));
        if (fAtr) {
            atr = atr.filter(s =>
                (s.numeroZona + ' ' + s.numeroSecao + ' ' + (s.nomeMunicipio || '') + ' ' + (s.bairro || '') + ' ' + (s.nomeLocal || ''))
                .toLowerCase().includes(fAtr)
            );
        }

        document.getElementById('cnt-atr-total').textContent = atr.length;
        const elAtr = document.getElementById('lista-atr');
        elAtr.innerHTML = !atr.length
            ? '<div style="padding:20px;text-align:center;color:#999;">Nenhuma seção delegada.</div>'
            : atr.map(s => {
                const local = [s.nomeLocal, s.bairro].filter(Boolean).join(' / ');
                const qtdM  = Number(s.qtd_membros_secao);
                const alerta = qtdM > 1
                    ? `<div><span class="badge-compart">⚠️ Compartilhada (${qtdM} pessoas: ${esc(s.nomes_membros)})</span></div>` : '';
                return `<label>
                    <input type="checkbox" class="cb-atr" value="${s.numeroZona}:${s.numeroSecao}">
                    <div><strong>${fmtSecao(s)}</strong>${local ? ' · ' + esc(local) : ''} <span style="color:#0c5460;font-size:11px;">(${fmtNum(s.votos_urna)} votos)</span>${alerta}</div>
                    <span class="mun">${esc(s.nomeMunicipio || '')}</span>
                </label>`;
            }).join('');
        document.getElementById('cnt-atr-marcadas').textContent = '0';
    }

    document.getElementById('filtro-disp-zona').addEventListener('input', () => membroAtivoId > 0 && renderPainelDelegacao(membroAtivoId));
    document.getElementById('filtro-disp-texto').addEventListener('input', () => membroAtivoId > 0 && renderPainelDelegacao(membroAtivoId));
    document.getElementById('filtro-atr-texto').addEventListener('input', () => membroAtivoId > 0 && renderPainelDelegacao(membroAtivoId));

    document.getElementById('lista-disp').addEventListener('change', () => {
        document.getElementById('cnt-disp-marcadas').textContent = document.querySelectorAll('#lista-disp .cb-disp:checked').length;
    });
    document.getElementById('lista-atr').addEventListener('change', () => {
        document.getElementById('cnt-atr-marcadas').textContent = document.querySelectorAll('#lista-atr .cb-atr:checked').length;
    });

    document.getElementById('btn-fechar-delegacao').addEventListener('click', () => {
        membroAtivoId = 0;
        document.getElementById('bloco-delegacao').style.display = 'none';
        renderPlanilha();
    });

    async function processarSecoes(acao, itens, btn) {
        const msgEl = document.getElementById('msg-delegacao');
        const fd = new FormData();
        fd.append('lider_id', String(LIDER_ID));
        fd.append('membro_id', String(membroAtivoId));
        fd.append('secoes', JSON.stringify(itens));

        btn.disabled = true;
        try {
            const res = await apiPost(ENDPOINT + '&ajax=' + acao, fd);
            msgEl.textContent = '✔ ' + res.msg;
            msgEl.style.color = '#217346';
            await carregarTudo();
        } catch (err) {
            msgEl.textContent = '✘ ' + err.message;
            msgEl.style.color = '#dc3545';
        } finally {
            btn.disabled = false;
        }
    }

    document.getElementById('btn-delegar-sel').addEventListener('click', function () {
        const itens = [...document.querySelectorAll('#lista-disp .cb-disp:checked')].map(cb => {
            const [z, s] = cb.value.split(':');
            return { z: Number(z), s: Number(s) };
        });
        if (itens.length) processarSecoes('secao_atribuir', itens, this);
    });

    document.getElementById('btn-remover-sel').addEventListener('click', function () {
        const itens = [...document.querySelectorAll('#lista-atr .cb-atr:checked')].map(cb => {
            const [z, s] = cb.value.split(':');
            return { z: Number(z), s: Number(s) };
        });
        if (itens.length) processarSecoes('secao_remover', itens, this);
    });

    carregarTudo(true);
})();
</script>
</body>
</html>