<?php
// ------------------------------------------------------------
// lideranca_grupo.php — Gestão do Grupo da Liderança e Delegação de Seções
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
$isAdmin        = $__ehAdmin;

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

// ============================================================
// PARÂMETRO PRINCIPAL: lider_id
// ============================================================
$liderId = (int)($_REQUEST['lider_id'] ?? 0);
if ($liderId <= 0) {
    die("Liderança não informada. Volte à listagem de lideranças e clique em Grupo.");
}

// Busca dados da Liderança e Coordenador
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

        // 1. CARREGAR TODOS OS DADOS DO GRUPO E SEÇÕES DA LIDERANÇA
        if ($acao === 'carregar') {
            $filtroCand = sqlFiltroCandVotos('v', 'c', $COL_VOTOS, $temTipoVotavel, $temCargoPergunta);

            // Seções atribuídas à liderança (lider_secao)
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

            // Integrantes do grupo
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
                 ORDER BY m.ativo DESC, m.nome ASC
            ";
            $stmt = $pdo->prepare($sqlMembros);
            $stmt->execute([
                ':cid' => (int)$lider['coordenador_id'],
                ':lid' => $liderId,
            ]);
            $membros = $stmt->fetchAll();

            // Vínculos membro <-> seção
            $stmt = $pdo->prepare("
                SELECT membro_id, numeroZona, numeroSecao
                  FROM lideranca_membro_secao
                 WHERE lider_id = :lid
                 ORDER BY numeroZona, numeroSecao
            ");
            $stmt->execute([':lid' => $liderId]);
            $vinculos = $stmt->fetchAll();

            // KPIs consolidados SEM DUPLICIDADE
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

        // 2. SALVAR / EDITAR INTEGRANTE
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

            if ($nome === '') throw new Exception('Informe o nome completo do integrante.');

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
                echo json_encode(['ok' => true, 'membro_id' => $membroId, 'msg' => 'Integrante atualizado com sucesso.']);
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
                echo json_encode(['ok' => true, 'membro_id' => (int)$pdo->lastInsertId(), 'msg' => 'Integrante adicionado ao grupo.']);
            }
            exit;
        }

        // 3. EXCLUIR INTEGRANTE
        if ($acao === 'membro_excluir') {
            if (!$__ehAdmin) throw new Exception('Sem permissão para excluir.');

            $membroId = (int)($_POST['membro_id'] ?? 0);
            if ($membroId <= 0) throw new Exception('Integrante inválido.');

            $stmt = $pdo->prepare("DELETE FROM lideranca_membros WHERE id = :id AND lider_id = :lid");
            $stmt->execute([':id' => $membroId, ':lid' => $liderId]);
            echo json_encode(['ok' => true, 'msg' => 'Integrante excluído do grupo.']);
            exit;
        }

        // 4. DELEGAR / REMOVER SEÇÕES PARA INTEGRANTE
        if ($acao === 'secao_atribuir' || $acao === 'secao_remover') {
            if (!$__ehAdmin) throw new Exception('Sem permissão para alterar seções.');

            $membroId = (int)($_POST['membro_id'] ?? 0);
            $raw      = $_POST['secoes'] ?? '[]';
            $arr      = json_decode($raw, true);

            if ($membroId <= 0) throw new Exception('Integrante inválido.');

            // Verifica se o integrante pertence à liderança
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
                // Valida se a seção pertence à liderança (mantém o vínculo com lider_secao)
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
                $msg = "$cnt seção(ões) removida(s) deste integrante (mantidas na liderança).";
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
<title>Grupo da Liderança — <?= htmlspecialchars($lider['nome']) ?></title>
<style>
    * { box-sizing: border-box; }
    body {
        font-family: Arial, sans-serif;
        margin: 20px;
        background: #f5f7fa;
        color: #333;
    }
    .topo-acoes {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 14px;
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

    .cabecalho-lider {
        background: #ffffff;
        border-left: 6px solid #6f42c1;
        border-radius: 8px;
        padding: 16px 20px;
        box-shadow: 0 1px 4px rgba(0,0,0,.08);
        margin-bottom: 20px;
    }
    .cabecalho-lider h1 {
        margin: 0 0 6px 0;
        font-size: 22px;
        color: #59359a;
    }
    .cabecalho-lider .meta-info {
        font-size: 13.5px;
        color: #555;
        display: flex;
        flex-wrap: wrap;
        gap: 14px;
    }
    .cabecalho-lider .aviso-regra {
        margin-top: 10px;
        padding: 8px 12px;
        background: #f5f0ff;
        border-radius: 6px;
        font-size: 12.5px;
        color: #4a2c82;
    }

    /* KPIs */
    .kpis {
        display: flex;
        gap: 15px;
        flex-wrap: wrap;
        margin-bottom: 22px;
    }
    .kpi {
        background: #fff;
        border-radius: 8px;
        padding: 14px 20px;
        box-shadow: 0 1px 3px rgba(0,0,0,.1);
        min-width: 210px;
        flex: 1;
        border-left: 5px solid #0069d9;
    }
    .kpi .rotulo { font-size: 11.5px; text-transform: uppercase; color: #666; letter-spacing: .8px; font-weight: bold; }
    .kpi .valor  { font-size: 26px; font-weight: bold; color: #0069d9; margin-top: 4px; }
    .kpi .mini   { font-size: 11.5px; color: #777; margin-top: 4px; }
    .kpi.roxo    { border-left-color: #6f42c1; } .kpi.roxo .valor  { color: #6f42c1; }
    .kpi.verde   { border-left-color: #28a745; } .kpi.verde .valor { color: #28a745; }
    .kpi.teal    { border-left-color: #17a2b8; } .kpi.teal .valor  { color: #17a2b8; }

    /* Card Seção */
    .card-box {
        background: #fff;
        border-radius: 8px;
        padding: 18px 20px;
        box-shadow: 0 1px 4px rgba(0,0,0,.08);
        margin-bottom: 22px;
    }
    .card-box h2 {
        margin: 0 0 14px 0;
        font-size: 17px;
        color: #333;
        border-bottom: 1px solid #eee;
        padding-bottom: 10px;
    }

    /* Formulário Integrante */
    .form-membro {
        background: #f8f5ff;
        border: 1px solid #e0d4fc;
        border-radius: 8px;
        padding: 14px 16px;
        margin-bottom: 18px;
    }
    .form-membro h3 {
        margin: 0 0 12px 0;
        font-size: 14.5px;
        color: #59359a;
    }
    .grid-form {
        display: grid;
        grid-template-columns: 2fr 1.2fr 1.5fr 1.1fr 0.9fr;
        gap: 10px;
        margin-bottom: 10px;
    }
    .campo label {
        display: block;
        font-size: 12px;
        font-weight: bold;
        margin-bottom: 4px;
        color: #444;
    }
    .campo input[type=text],
    .campo input[type=number] {
        width: 100%;
        padding: 8px 10px;
        border: 1px solid #ccc;
        border-radius: 4px;
        font-size: 13.5px;
        font-family: inherit;
    }
    .form-rodape {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        margin-top: 8px;
    }

    /* Botões */
    .btn {
        display: inline-block;
        padding: 7px 13px;
        border-radius: 4px;
        border: none;
        cursor: pointer;
        text-decoration: none;
        font-size: 13px;
        font-family: inherit;
        font-weight: bold;
    }
    .btn:disabled { opacity: 0.6; cursor: not-allowed; }
    .btn-salvar   { background: #28a745; color: #fff; } .btn-salvar:hover   { background: #1e7e34; }
    .btn-cancelar { background: #6c757d; color: #fff; } .btn-cancelar:hover { background: #5a6268; }
    .btn-editar   { background: #0069d9; color: #fff; font-size: 12px; padding: 5px 9px; } .btn-editar:hover { background: #0053b3; }
    .btn-excluir  { background: #dc3545; color: #fff; font-size: 12px; padding: 5px 9px; } .btn-excluir:hover { background: #b02a37; }
    .btn-secoes   { background: #6f42c1; color: #fff; font-size: 12px; padding: 5px 10px; } .btn-secoes:hover { background: #59359a; }
    .btn-danger   { background: #dc3545; color: #fff; } .btn-danger:hover { background: #b02a37; }

    /* Tabela */
    table {
        border-collapse: collapse;
        width: 100%;
        background: #fff;
    }
    th, td {
        border: 1px solid #ddd;
        padding: 8px 10px;
        text-align: left;
        vertical-align: top;
        font-size: 13px;
    }
    th { background: #6f42c1; color: #fff; }
    tr:nth-child(even) { background: #faf9fc; }
    tr:hover { background: #f2ecfb; }
    tr.linha-ativa {
        background: #ede5ff !important;
        outline: 2px solid #6f42c1;
    }
    .num { text-align: right; }
    .centro { text-align: center; }

    .badge {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 12px;
        font-size: 11px;
        font-weight: bold;
    }
    .badge-ativo   { background: #d4f5dd; color: #1c7a34; }
    .badge-inativo { background: #f0f0f0; color: #888; }
    .badge-sec     { background: #fff8e1; color: #8a6d00; }
    .badge-votos   { background: #fff0e0; color: #c25b00; }
    .badge-urnas   { background: #d9edf7; color: #0c5460; }
    .badge-compart { background: #fff3cd; color: #856404; border: 1px solid #ffeeba; }
    .vazio { color: #999; font-style: italic; font-size: 12px; }

    .lista-secoes {
        font-family: 'Courier New', monospace;
        font-size: 11.5px;
        color: #0a3d62;
        background: #f4f9ff;
        border-left: 3px solid #6f42c1;
        padding: 5px 8px;
        border-radius: 4px;
        max-height: 75px;
        overflow: auto;
        line-height: 1.6;
    }
    .lista-secoes .tag {
        display: inline-block;
        background: #ede5ff;
        color: #59359a;
        padding: 1px 5px;
        border-radius: 3px;
        margin: 1px 3px 1px 0;
        font-weight: bold;
    }

    /* Split Delegação de Seções */
    .split {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 16px;
    }
    .col {
        background: #fafafa;
        border: 1px solid #e0e0e0;
        border-radius: 8px;
        display: flex;
        flex-direction: column;
    }
    .col h3 {
        margin: 0;
        padding: 11px 14px;
        font-size: 13.5px;
        color: #fff;
        border-radius: 7px 7px 0 0;
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .col h3 .cont {
        background: rgba(255,255,255,.3);
        border-radius: 10px;
        padding: 1px 8px;
        font-size: 11px;
    }
    .col.esq h3 { background: #6f42c1; }
    .col.dir h3 { background: #0d9488; }

    .filtros-col {
        display: flex;
        gap: 8px;
        padding: 10px;
        background: #fff;
        border-bottom: 1px solid #e5e5e5;
    }
    .filtros-col input[type=text] {
        width: 100%;
        padding: 7px 9px;
        border: 1px solid #ccc;
        border-radius: 4px;
        font-size: 12.5px;
    }
    .filtros-col .input-zona {
        flex: 0 0 85px;
    }
    .lista {
        flex: 1;
        overflow-y: auto;
        padding: 8px;
        height: 380px;
        background: #fff;
    }
    .lista label {
        display: flex;
        align-items: flex-start;
        gap: 9px;
        padding: 7px 8px;
        border-radius: 5px;
        font-size: 12.5px;
        cursor: pointer;
        border-bottom: 1px solid #f2f2f2;
    }
    .lista label:hover { background: #f3eeff; }
    .lista input[type=checkbox] {
        margin-top: 2px;
        transform: scale(1.15);
    }
    .lista .mun {
        color: #666;
        font-size: 11px;
        margin-left: auto;
        text-align: right;
        white-space: nowrap;
    }
    .acao {
        padding: 10px 12px;
        border-top: 1px solid #e5e5e5;
        background: #fff;
        display: flex;
        gap: 8px;
        align-items: center;
        flex-wrap: wrap;
        border-radius: 0 0 7px 7px;
    }
    .acao .info-mini {
        font-size: 12px;
        color: #666;
        margin-left: auto;
        font-weight: bold;
    }

    @media (max-width: 900px) {
        .grid-form { grid-template-columns: 1fr 1fr; }
        .split { grid-template-columns: 1fr; }
    }
</style>
</head>
<body>

<div class="topo-acoes">
    <a href="cadastrar_liderancas.php?ano=<?= (int)$lider['ano_campanha'] ?>&candidato=<?= (int)$lider['numero_candidato'] ?>&coordenador=<?= (int)$lider['coordenador_id'] ?>" class="link-voltar">
        &larr; Voltar para Lideranças
    </a>
    <button type="button" class="btn btn-cancelar" onclick="window.close();">✖ Fechar esta aba</button>
</div>

<div class="barra-usuario">
    <span>👤 Olá, <strong><?= htmlspecialchars($__u['nome'] ?? '—') ?></strong></span>
    <span class="perfil-tag <?= htmlspecialchars($__classePerfil) ?>"><?= htmlspecialchars($__rotuloPerfil) ?></span>
</div>

<!-- CABEÇALHO DA LIDERANÇA -->
<div class="cabecalho-lider">
    <h1>👥 Grupo da Liderança: <?= htmlspecialchars($lider['nome']) ?></h1>
    <div class="meta-info">
        <span><strong>Coordenador:</strong> <?= htmlspecialchars($lider['coordenador_nome']) ?></span>
        <span>·</span>
        <span><strong>Campanha:</strong> Ano <?= (int)$lider['ano_campanha'] ?> · Candidato Nº <?= (int)$lider['numero_candidato'] ?></span>
        <?php if (!empty($lider['telefone'])): ?>
            <span>·</span>
            <span><strong>Telefone:</strong> <?= htmlspecialchars($lider['telefone']) ?></span>
        <?php endif; ?>
    </div>

</div>

<!-- KPIs CONSOLIDADOS -->
<div class="kpis">
    <div class="kpi roxo">
        <div class="rotulo">Integrantes Ativos</div>
        <div class="valor" id="kpi-membros">0</div>
        <div class="mini" id="kpi-membros-total">0 cadastrados</div>
    </div>
    <div class="kpi">
        <div class="rotulo">Seções Delegadas (Únicas)</div>
        <div class="valor" id="kpi-secoes">0 / 0</div>
        <div class="mini" id="kpi-secoes-detalhe">0 compartilhadas · 0 sem delegado</div>
    </div>
    <div class="kpi teal">
        <div class="rotulo">Expectativa do Grupo</div>
        <div class="valor" id="kpi-expectativa">0</div>
        <div class="mini">Soma das metas individuais</div>
    </div>
    <div class="kpi verde">
        <div class="rotulo">Votos Reais do Grupo (Únicos)</div>
        <div class="valor" id="kpi-votos-unicos">0</div>
        <div class="mini" id="kpi-votos-naodel">0 votos em seções sem delegado</div>
    </div>
</div>

<!-- BLOCO 1: CRUD DE INTEGRANTES DO GRUPO -->
<div class="card-box">
    <h2>1. Integrantes do Grupo</h2>

    <?php if ($__ehAdmin): ?>
    <form id="form-membro" class="form-membro">
        <input type="hidden" id="m-id" value="0">
        <h3 id="form-membro-titulo">+ Novo Integrante</h3>

        <div class="grid-form">
            <div class="campo">
                <label for="m-nome">Nome completo *</label>
                <input type="text" id="m-nome" required maxlength="200" placeholder="Ex: Ana Maria da Silva">
            </div>
            <div class="campo">
                <label for="m-apelido">Apelido</label>
                <input type="text" id="m-apelido" maxlength="100" placeholder="Ex: Aninha">
            </div>
            <div class="campo">
                <label for="m-comunidade">Comunidade / Bairro</label>
                <input type="text" id="m-comunidade" maxlength="150" placeholder="Ex: Alto do Céu">
            </div>
            <div class="campo">
                <label for="m-telefone">Telefone / WhatsApp</label>
                <input type="text" id="m-telefone" maxlength="20" placeholder="(81) 99999-0000">
            </div>
            <div class="campo">
                <label for="m-expectativa">Meta de Votos</label>
                <input type="number" id="m-expectativa" min="0" step="1" value="0">
            </div>
        </div>

        <div class="campo" style="margin-bottom:8px;">
            <label for="m-observacoes">Observações (área de atuação, rua, referência)</label>
            <input type="text" id="m-observacoes" maxlength="255" placeholder="Opcional">
        </div>

        <div class="form-rodape">
            <label style="display:flex;align-items:center;gap:6px;font-size:13px;cursor:pointer;">
                <input type="checkbox" id="m-ativo" checked> Integrante ativo
            </label>

            <div style="display:flex;align-items:center;gap:8px;">
                <span id="msg-membro" style="font-size:13px;font-weight:bold;"></span>
                <button type="button" class="btn btn-cancelar" id="btn-cancelar-edicao" style="display:none;">Cancelar Edição</button>
                <button type="submit" class="btn btn-salvar" id="btn-salvar-membro">Salvar Integrante</button>
            </div>
        </div>
    </form>
    <?php endif; ?>

    <table>
        <thead>
            <tr>
                <th style="width:40px;">#</th>
                <th>Integrante</th>
                <th>Comunidade / Bairro</th>
                <th>Telefone</th>
                <th class="centro" style="width:75px;">Seções</th>
                <th>Seções Delegadas</th>
                <th class="num" style="width:90px;">Meta</th>
                <th class="num" style="width:105px;" title="Soma das urnas das seções deste integrante">Votos Seções</th>
                <th class="centro" style="width:65px;">Ativo</th>
                <th style="width:230px;">Ações</th>
            </tr>
        </thead>
        <tbody id="tbody-membros">
            <tr><td colspan="10" style="text-align:center;color:#999;padding:20px;">Carregando integrantes...</td></tr>
        </tbody>
    </table>
</div>

<!-- BLOCO 2: DELEGAÇÃO DE SEÇÕES PARA O INTEGRANTE SELECIONADO -->
<div class="card-box" id="bloco-delegacao" style="display:none; border-top: 4px solid #6f42c1;">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;flex-wrap:wrap;gap:10px;border-bottom:1px solid #eee;padding-bottom:10px;">
        <h2 style="margin:0;border:none;padding:0;color:#59359a;">
            2. Delegar Seções para: <span id="lbl-membro-selecionado" style="text-decoration:underline;">—</span>
        </h2>
        <button type="button" class="btn btn-cancelar" id="btn-fechar-delegacao">Fechar painel</button>
    </div>

    <div class="split">
        <!-- ESQUERDA: SEÇÕES DA LIDERANÇA -->
        <div class="col esq">
            <h3>📋 Seções da Liderança (disponíveis para delegar)
                <span class="cont" id="cnt-disp-total">0</span>
            </h3>
            <div class="filtros-col">
                <input type="text" id="filtro-disp-zona" class="input-zona" placeholder="Zona">
                <input type="text" id="filtro-disp-texto" placeholder="Filtrar seção, escola, bairro ou integrante...">
            </div>
            <div class="lista" id="lista-disp"></div>
            <div class="acao">
                <button type="button" class="btn btn-secoes" id="btn-delegar-sel" style="padding:8px 14px;font-size:13px;">
                    → Delegar selecionadas
                </button>
                <span class="info-mini"><span id="cnt-disp-marcadas">0</span> marcadas</span>
            </div>
        </div>

        <!-- DIREITA: SEÇÕES DO INTEGRANTE -->
        <div class="col dir">
            <h3>✅ Seções sob responsabilidade deste Integrante
                <span class="cont" id="cnt-atr-total">0</span>
            </h3>
            <div class="filtros-col">
                <input type="text" id="filtro-atr-texto" placeholder="Filtrar seção, escola ou bairro...">
            </div>
            <div class="lista" id="lista-atr"></div>
            <div class="acao">
                <button type="button" class="btn btn-danger" id="btn-remover-sel">
                    ← Remover selecionadas
                </button>
                <span class="info-mini"><span id="cnt-atr-marcadas">0</span> marcadas</span>
            </div>
        </div>
    </div>

    <div id="msg-delegacao" style="margin-top:12px;font-size:13.5px;font-weight:bold;"></div>
</div>

<script>
(function () {
    const LIDER_ID    = <?= (int)$liderId ?>;
    const PODE_EDITAR = <?= $__ehAdmin ? 'true' : 'false' ?>;

    let secoesLider   = [];
    let membros       = [];
    let vinculos      = [];
    let membroAtivoId = 0;

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, m => ({
            '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'
        }[m]));
    }

    function fmtNum(n) {
        return Number(n || 0).toLocaleString('pt-BR');
    }

    function fmtSecao(s) {
        return '#Z' + s.numeroZona + '-S' + s.numeroSecao;
    }

    async function apiGet(url) {
        const resp = await fetch(url);
        const text = await resp.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (e) {
            throw new Error('Resposta inválida do servidor: ' + text.substring(0, 200));
        }
        if (!resp.ok || !data.ok) {
            throw new Error(data.msg || ('Erro HTTP ' + resp.status));
        }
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
        if (!resp.ok || !data.ok) {
            throw new Error(data.msg || ('Erro HTTP ' + resp.status));
        }
        return data;
    }

    // ============================================================
    // CARREGAR DADOS DA PÁGINA
    // ============================================================
    async function carregarTudo() {
        try {
            const data = await apiGet('lideranca_grupo.php?lider_id=' + LIDER_ID + '&ajax=carregar');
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
            document.getElementById('kpi-votos-naodel').textContent   = fmtNum(st.votos_nao_delegados) + ' votos em seções sem delegado';

            renderTabelaMembros();

            if (membroAtivoId > 0) {
                const existe = membros.find(m => Number(m.id) === membroAtivoId);
                if (existe) {
                    renderPainelDelegacao(membroAtivoId);
                } else {
                    membroAtivoId = 0;
                    document.getElementById('bloco-delegacao').style.display = 'none';
                }
            }
        } catch (err) {
            document.getElementById('tbody-membros').innerHTML =
                '<tr><td colspan="10" style="text-align:center;color:#dc3545;padding:20px;">✘ ' + esc(err.message) + '</td></tr>';
        }
    }

    // ============================================================
    // TABELA DE INTEGRANTES
    // ============================================================
    function renderTabelaMembros() {
        const tbody = document.getElementById('tbody-membros');
        if (!membros.length) {
            tbody.innerHTML = '<tr><td colspan="10" style="text-align:center;color:#999;padding:20px;">Nenhum integrante cadastrado neste grupo ainda.</td></tr>';
            return;
        }

        let html = '';
        membros.forEach((m, idx) => {
            const idNum = Number(m.id);
            const ativo = Number(m.ativo) === 1;
            const tags = m.secoes_str
                ? m.secoes_str.split(', ').map(t => '<span class="tag">' + esc(t) + '</span>').join('')
                : '<span class="vazio">Nenhuma seção</span>';

            html += '<tr class="' + (idNum === membroAtivoId ? 'linha-ativa' : '') + '" data-id="' + idNum + '">'
                 +    '<td>' + (idx + 1) + '</td>'
                 +    '<td><strong>' + esc(m.nome) + '</strong>'
                 +      (m.apelido ? ' <span style="color:#6f42c1;font-size:12px;">(' + esc(m.apelido) + ')</span>' : '')
                 +      (m.observacoes ? '<div style="font-size:11px;color:#666;margin-top:2px;">' + esc(m.observacoes) + '</div>' : '')
                 +    '</td>'
                 +    '<td>' + (m.comunidade_bairro ? esc(m.comunidade_bairro) : '<span class="vazio">—</span>') + '</td>'
                 +    '<td>' + (m.telefone ? esc(m.telefone) : '<span class="vazio">—</span>') + '</td>'
                 +    '<td class="centro"><span class="badge badge-sec">' + fmtNum(m.qtd_secoes) + '</span></td>'
                 +    '<td><div class="lista-secoes">' + tags + '</div></td>'
                 +    '<td class="num">' + (Number(m.expectativa_votos) > 0 ? '<span class="badge badge-votos">' + fmtNum(m.expectativa_votos) + '</span>' : '<span class="vazio">—</span>') + '</td>'
                 +    '<td class="num">' + (Number(m.votos_secoes_membro) > 0 ? '<span class="badge badge-urnas">' + fmtNum(m.votos_secoes_membro) + '</span>' : '<span class="vazio">—</span>') + '</td>'
                 +    '<td class="centro">' + (ativo ? '<span class="badge badge-ativo">Sim</span>' : '<span class="badge badge-inativo">Não</span>') + '</td>'
                 +    '<td>'
                 +      '<div style="display:flex;gap:5px;flex-wrap:wrap;">'
                 +        '<button type="button" class="btn btn-secoes" data-acao="secoes" data-id="' + idNum + '">📍 Seções</button>'
                 +        (PODE_EDITAR ? '<button type="button" class="btn btn-editar" data-acao="editar" data-id="' + idNum + '">Editar</button>' : '')
                 +        (PODE_EDITAR ? '<button type="button" class="btn btn-excluir" data-acao="excluir" data-id="' + idNum + '">Excluir</button>' : '')
                 +      '</div>'
                 +    '</td>'
                 + '</tr>';
        });
        tbody.innerHTML = html;
    }

    // Eventos na tabela de integrantes
    document.getElementById('tbody-membros').addEventListener('click', async function (e) {
        const btn = e.target.closest('button[data-acao]');
        if (!btn) return;

        const acao = btn.getAttribute('data-acao');
        const id   = Number(btn.getAttribute('data-id'));
        const m    = membros.find(x => Number(x.id) === id);
        if (!m) return;

        if (acao === 'secoes') {
            membroAtivoId = id;
            document.getElementById('filtro-disp-zona').value = '';
            document.getElementById('filtro-disp-texto').value = '';
            document.getElementById('filtro-atr-texto').value = '';
            document.getElementById('msg-delegacao').textContent = '';
            renderTabelaMembros();
            renderPainelDelegacao(id);
            document.getElementById('bloco-delegacao').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        if (acao === 'editar') {
            document.getElementById('m-id').value = m.id;
            document.getElementById('m-nome').value = m.nome || '';
            document.getElementById('m-apelido').value = m.apelido || '';
            document.getElementById('m-comunidade').value = m.comunidade_bairro || '';
            document.getElementById('m-telefone').value = m.telefone || '';
            document.getElementById('m-expectativa').value = m.expectativa_votos || 0;
            document.getElementById('m-observacoes').value = m.observacoes || '';
            document.getElementById('m-ativo').checked = (Number(m.ativo) === 1);

            document.getElementById('form-membro-titulo').textContent = '✏️ Editando Integrante: ' + m.nome;
            document.getElementById('btn-salvar-membro').textContent = 'Salvar Alterações';
            document.getElementById('btn-cancelar-edicao').style.display = 'inline-block';
            document.getElementById('msg-membro').textContent = '';
            document.getElementById('m-nome').focus();
        }

        if (acao === 'excluir') {
            if (!confirm('Excluir "' + m.nome + '" do grupo?\n\nAs seções delegadas a este integrante serão desvinculadas dele, mas continuarão atribuídas à liderança.')) return;
            try {
                const fd = new FormData();
                fd.append('lider_id', String(LIDER_ID));
                fd.append('membro_id', String(id));
                await apiPost('lideranca_grupo.php?lider_id=' + LIDER_ID + '&ajax=membro_excluir', fd);
                if (membroAtivoId === id) {
                    membroAtivoId = 0;
                    document.getElementById('bloco-delegacao').style.display = 'none';
                }
                await carregarTudo();
            } catch (err) {
                alert('Erro: ' + err.message);
            }
        }
    });

    // ============================================================
    // FORMULÁRIO SALVAR / EDITAR INTEGRANTE
    // ============================================================
    function resetarFormMembro() {
        document.getElementById('m-id').value = '0';
        document.getElementById('form-membro').reset();
        document.getElementById('m-ativo').checked = true;
        document.getElementById('form-membro-titulo').textContent = '+ Novo Integrante';
        document.getElementById('btn-salvar-membro').textContent = 'Salvar Integrante';
        document.getElementById('btn-cancelar-edicao').style.display = 'none';
    }

    const formMembro = document.getElementById('form-membro');
    if (formMembro) {
        formMembro.addEventListener('submit', async function (e) {
            e.preventDefault();
            const msgEl = document.getElementById('msg-membro');
            const btnSalvar = document.getElementById('btn-salvar-membro');

            const fd = new FormData();
            fd.append('lider_id', String(LIDER_ID));
            fd.append('membro_id', document.getElementById('m-id').value);
            fd.append('nome', document.getElementById('m-nome').value);
            fd.append('apelido', document.getElementById('m-apelido').value);
            fd.append('comunidade_bairro', document.getElementById('m-comunidade').value);
            fd.append('telefone', document.getElementById('m-telefone').value);
            fd.append('expectativa_votos', document.getElementById('m-expectativa').value);
            fd.append('observacoes', document.getElementById('m-observacoes').value);
            fd.append('ativo', document.getElementById('m-ativo').checked ? '1' : '0');

            btnSalvar.disabled = true;
            msgEl.textContent = 'Salvando...';
            msgEl.style.color = '#6c757d';

            try {
                const res = await apiPost('lideranca_grupo.php?lider_id=' + LIDER_ID + '&ajax=membro_salvar', fd);
                resetarFormMembro();
                msgEl.textContent = '✔ ' + res.msg;
                msgEl.style.color = '#28a745';
                await carregarTudo();
            } catch (err) {
                msgEl.textContent = '✘ ' + err.message;
                msgEl.style.color = '#dc3545';
            } finally {
                btnSalvar.disabled = false;
            }
        });

        document.getElementById('btn-cancelar-edicao').addEventListener('click', function () {
            resetarFormMembro();
            document.getElementById('msg-membro').textContent = '';
        });
    }

    // ============================================================
    // PAINEL DE DELEGAÇÃO DE SEÇÕES
    // ============================================================
    function renderPainelDelegacao(mid) {
        const membro = membros.find(m => Number(m.id) === Number(mid));
        if (!membro) return;

        const bloco = document.getElementById('bloco-delegacao');
        bloco.style.display = 'block';
        document.getElementById('lbl-membro-selecionado').textContent =
            membro.nome + (membro.comunidade_bairro ? ' (' + membro.comunidade_bairro + ')' : '');

        // Chaves já vinculadas a ESTE integrante
        const minhasChaves = new Set(
            vinculos
                .filter(v => Number(v.membro_id) === Number(mid))
                .map(v => Number(v.numeroZona) + '_' + Number(v.numeroSecao))
        );

        const fZona  = document.getElementById('filtro-disp-zona').value.trim();
        const fTexto = document.getElementById('filtro-disp-texto').value.toLowerCase().trim();
        const fAtr   = document.getElementById('filtro-atr-texto').value.toLowerCase().trim();

        // Coluna Esquerda: Todas as seções da liderança que ainda não estão com ESTE integrante
        let disp = secoesLider.filter(s => !minhasChaves.has(Number(s.numeroZona) + '_' + Number(s.numeroSecao)));
        if (fZona) {
            disp = disp.filter(s => String(s.numeroZona) === fZona);
        }
        if (fTexto) {
            disp = disp.filter(s =>
                (s.numeroZona + ' ' + s.numeroSecao + ' ' + (s.nomeMunicipio || '') + ' ' + (s.bairro || '') + ' ' + (s.nomeLocal || '') + ' ' + (s.nomes_membros || ''))
                .toLowerCase().includes(fTexto)
            );
        }

        document.getElementById('cnt-disp-total').textContent = disp.length;
        const elDisp = document.getElementById('lista-disp');
        if (!disp.length) {
            elDisp.innerHTML = '<div style="padding:20px;text-align:center;color:#999;">Nenhuma seção disponível.</div>';
        } else {
            let h = '';
            disp.forEach(s => {
                const local = [s.nomeLocal, s.bairro].filter(Boolean).join(' / ');
                const jaTem = Number(s.qtd_membros_secao) > 0;
                const alerta = jaTem
                    ? '<div style="margin-top:3px;"><span class="badge badge-compart">⚠️ Já delegada para: ' + esc(s.nomes_membros) + '</span></div>'
                    : '';
                h += '<label>'
                   +   '<input type="checkbox" class="cb-disp" value="' + Number(s.numeroZona) + ':' + Number(s.numeroSecao) + '">'
                   +   '<div>'
                   +     '<strong>' + fmtSecao(s) + '</strong>'
                   +     (local ? ' · ' + esc(local) : '')
                   +     ' <span style="color:#0c5460;font-size:11.5px;">(' + fmtNum(s.votos_urna) + ' votos)</span>'
                   +     alerta
                   +   '</div>'
                   +   '<span class="mun">' + esc(s.nomeMunicipio || '') + '</span>'
                   + '</label>';
            });
            elDisp.innerHTML = h;
        }
        document.getElementById('cnt-disp-marcadas').textContent = '0';

        // Coluna Direita: Seções deste integrante
        let atr = secoesLider.filter(s => minhasChaves.has(Number(s.numeroZona) + '_' + Number(s.numeroSecao)));
        if (fAtr) {
            atr = atr.filter(s =>
                (s.numeroZona + ' ' + s.numeroSecao + ' ' + (s.nomeMunicipio || '') + ' ' + (s.bairro || '') + ' ' + (s.nomeLocal || ''))
                .toLowerCase().includes(fAtr)
            );
        }

        document.getElementById('cnt-atr-total').textContent = atr.length;
        const elAtr = document.getElementById('lista-atr');
        if (!atr.length) {
            elAtr.innerHTML = '<div style="padding:20px;text-align:center;color:#999;">Nenhuma seção delegada a este integrante.</div>';
        } else {
            let h = '';
            atr.forEach(s => {
                const local = [s.nomeLocal, s.bairro].filter(Boolean).join(' / ');
                const qtdM  = Number(s.qtd_membros_secao);
                const alerta = qtdM > 1
                    ? '<div style="margin-top:3px;"><span class="badge badge-compart">⚠️ Compartilhada (' + qtdM + ' pessoas: ' + esc(s.nomes_membros) + ')</span></div>'
                    : '';
                h += '<label>'
                   +   '<input type="checkbox" class="cb-atr" value="' + Number(s.numeroZona) + ':' + Number(s.numeroSecao) + '">'
                   +   '<div>'
                   +     '<strong>' + fmtSecao(s) + '</strong>'
                   +     (local ? ' · ' + esc(local) : '')
                   +     ' <span style="color:#0c5460;font-size:11.5px;">(' + fmtNum(s.votos_urna) + ' votos)</span>'
                   +     alerta
                   +   '</div>'
                   +   '<span class="mun">' + esc(s.nomeMunicipio || '') + '</span>'
                   + '</label>';
            });
            elAtr.innerHTML = h;
        }
        document.getElementById('cnt-atr-marcadas').textContent = '0';
    }

    // Filtros em tempo real no split
    document.getElementById('filtro-disp-zona').addEventListener('input', () => {
        if (membroAtivoId > 0) renderPainelDelegacao(membroAtivoId);
    });
    document.getElementById('filtro-disp-texto').addEventListener('input', () => {
        if (membroAtivoId > 0) renderPainelDelegacao(membroAtivoId);
    });
    document.getElementById('filtro-atr-texto').addEventListener('input', () => {
        if (membroAtivoId > 0) renderPainelDelegacao(membroAtivoId);
    });

    // Contadores de checkboxes marcados
    document.getElementById('lista-disp').addEventListener('change', () => {
        const n = document.querySelectorAll('#lista-disp .cb-disp:checked').length;
        document.getElementById('cnt-disp-marcadas').textContent = n;
    });
    document.getElementById('lista-atr').addEventListener('change', () => {
        const n = document.querySelectorAll('#lista-atr .cb-atr:checked').length;
        document.getElementById('cnt-atr-marcadas').textContent = n;
    });

    document.getElementById('btn-fechar-delegacao').addEventListener('click', () => {
        membroAtivoId = 0;
        document.getElementById('bloco-delegacao').style.display = 'none';
        renderTabelaMembros();
    });

    // Enviar delegação / remoção
    async function processarSecoes(acao, itens, btn) {
        const msgEl = document.getElementById('msg-delegacao');
        if (membroAtivoId <= 0) {
            msgEl.textContent = '✘ Selecione um integrante clicando em 📍 Seções.';
            msgEl.style.color = '#dc3545';
            return;
        }

        const fd = new FormData();
        fd.append('lider_id', String(LIDER_ID));
        fd.append('membro_id', String(membroAtivoId));
        fd.append('secoes', JSON.stringify(itens));

        btn.disabled = true;
        msgEl.textContent = 'Processando...';
        msgEl.style.color = '#6c757d';

        try {
            const res = await apiPost('lideranca_grupo.php?lider_id=' + LIDER_ID + '&ajax=' + acao, fd);
            msgEl.textContent = '✔ ' + res.msg;
            msgEl.style.color = '#28a745';
            await carregarTudo();
        } catch (err) {
            msgEl.textContent = '✘ ' + err.message;
            msgEl.style.color = '#dc3545';
        } finally {
            btn.disabled = false;
        }
    }

    document.getElementById('btn-delegar-sel').addEventListener('click', function () {
        const itens = [];
        document.querySelectorAll('#lista-disp .cb-disp:checked').forEach(cb => {
            const [z, s] = cb.value.split(':');
            itens.push({ z: Number(z), s: Number(s) });
        });
        if (!itens.length) {
            const msgEl = document.getElementById('msg-delegacao');
            msgEl.textContent = '⚠️ Marque ao menos uma seção na lista da esquerda.';
            msgEl.style.color = '#856404';
            return;
        }
        processarSecoes('secao_atribuir', itens, this);
    });

    document.getElementById('btn-remover-sel').addEventListener('click', function () {
        const itens = [];
        document.querySelectorAll('#lista-atr .cb-atr:checked').forEach(cb => {
            const [z, s] = cb.value.split(':');
            itens.push({ z: Number(z), s: Number(s) });
        });
        if (!itens.length) {
            const msgEl = document.getElementById('msg-delegacao');
            msgEl.textContent = '⚠️ Marque ao menos uma seção na lista da direita.';
            msgEl.style.color = '#856404';
            return;
        }
        processarSecoes('secao_remover', itens, this);
    });

    // Inicializa
    carregarTudo();
})();
</script>

</body>
</html>