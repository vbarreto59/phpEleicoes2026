<?php
// ------------------------------------------------------------
// limpar_equipe.php — Exclusão Hierárquica e Limpeza Geral
// (Coordenadores -> Lideranças -> Membros -> Vínculos de Seção)
// ------------------------------------------------------------
require_once __DIR__ . '/conn_eleicoes.php';
require_once __DIR__ . '/auth.php';
date_default_timezone_set('America/Sao_Paulo');

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

if (!isset($pdo) || !($pdo instanceof PDO)) {
    $pdo = new PDO(
        "mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4",
        $DB_USER, $DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
}

// ============================================================
// USUÁRIO LOGADO E PERMISSÕES (Somente Superadmin / Dono)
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
$__podeLimpar   = (($__ehSuper || $__ehAdminNivel) && $__ehDono);

$__rotuloPerfil = function_exists('rotuloPerfil') ? rotuloPerfil($__perfil) : strtoupper($__perfil);
$__classePerfil = function_exists('classePerfil') ? classePerfil($__perfil) : ('perfil-' . $__perfil);

// ============================================================
// DETECÇÃO DE TABELAS EXISTENTES NO BANCO
// ============================================================
function tabelaExiste(PDO $pdo, string $tabela): bool {
    $sql = "SHOW TABLES LIKE " . $pdo->quote($tabela);
    return (bool)$pdo->query($sql)->fetchColumn();
}

$temCoord         = tabelaExiste($pdo, 'coordenadores');
$temCoordSecao    = tabelaExiste($pdo, 'coordenador_secao');
$temLiderancas    = tabelaExiste($pdo, 'liderancas');
$temLiderSecao    = tabelaExiste($pdo, 'lider_secao');
$temMembros       = tabelaExiste($pdo, 'lideranca_membros');
$temMembroSecao   = tabelaExiste($pdo, 'lideranca_membro_secao');
$temRepasses      = tabelaExiste($pdo, 'repasses_financeiros');

// ============================================================
// FUNÇÕES DE EXCLUSÃO HIERÁRQUICA (em ordem reversa de FK)
// ============================================================
function excluirMembroHierarquico(PDO $pdo, int $membroId, bool $temMembroSecao, bool $temMembros): array {
    $res = ['membro_secao' => 0, 'membros' => 0];
    if ($temMembroSecao) {
        $st = $pdo->prepare("DELETE FROM lideranca_membro_secao WHERE membro_id = :id");
        $st->execute([':id' => $membroId]);
        $res['membro_secao'] += $st->rowCount();
    }
    if ($temMembros) {
        $st = $pdo->prepare("DELETE FROM lideranca_membros WHERE id = :id");
        $st->execute([':id' => $membroId]);
        $res['membros'] += $st->rowCount();
    }
    return $res;
}

function excluirLiderancaHierarquica(
    PDO $pdo,
    int $liderId,
    bool $temMembroSecao,
    bool $temMembros,
    bool $temLiderSecao,
    bool $temLiderancas,
    bool $temRepasses
): array {
    $res = ['repasses' => 0, 'membro_secao' => 0, 'membros' => 0, 'lider_secao' => 0, 'liderancas' => 0];

    if ($temRepasses) {
        // Remove repasses vinculados à liderança se a coluna existir
        $cols = $pdo->query("SHOW COLUMNS FROM repasses_financeiros")->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('lider_id', $cols, true)) {
            $st = $pdo->prepare("DELETE FROM repasses_financeiros WHERE lider_id = :id");
            $st->execute([':id' => $liderId]);
            $res['repasses'] += $st->rowCount();
        }
    }

    if ($temMembroSecao) {
        $st = $pdo->prepare("DELETE FROM lideranca_membro_secao WHERE lider_id = :id");
        $st->execute([':id' => $liderId]);
        $res['membro_secao'] += $st->rowCount();
    }
    if ($temMembros) {
        $st = $pdo->prepare("DELETE FROM lideranca_membros WHERE lider_id = :id");
        $st->execute([':id' => $liderId]);
        $res['membros'] += $st->rowCount();
    }
    if ($temLiderSecao) {
        $st = $pdo->prepare("DELETE FROM lider_secao WHERE lider_id = :id");
        $st->execute([':id' => $liderId]);
        $res['lider_secao'] += $st->rowCount();
    }
    if ($temLiderancas) {
        $st = $pdo->prepare("DELETE FROM liderancas WHERE id = :id");
        $st->execute([':id' => $liderId]);
        $res['liderancas'] += $st->rowCount();
    }
    return $res;
}

function excluirCoordenadorHierarquico(
    PDO $pdo,
    int $coordId,
    bool $temMembroSecao,
    bool $temMembros,
    bool $temLiderSecao,
    bool $temLiderancas,
    bool $temCoordSecao,
    bool $temCoord,
    bool $temRepasses
): array {
    $res = [
        'repasses'      => 0,
        'membro_secao'  => 0,
        'membros'       => 0,
        'lider_secao'   => 0,
        'liderancas'    => 0,
        'coord_secao'   => 0,
        'coordenadores' => 0,
    ];

    if ($temRepasses) {
        $cols = $pdo->query("SHOW COLUMNS FROM repasses_financeiros")->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('coordenador_id', $cols, true)) {
            $st = $pdo->prepare("DELETE FROM repasses_financeiros WHERE coordenador_id = :id");
            $st->execute([':id' => $coordId]);
            $res['repasses'] += $st->rowCount();
        }
    }

    if ($temLiderancas) {
        $stLids = $pdo->prepare("SELECT id FROM liderancas WHERE coordenador_id = :cid");
        $stLids->execute([':cid' => $coordId]);
        $lids = $stLids->fetchAll(PDO::FETCH_COLUMN);

        foreach ($lids as $lid) {
            $sub = excluirLiderancaHierarquica(
                $pdo, (int)$lid,
                $temMembroSecao, $temMembros, $temLiderSecao, $temLiderancas, $temRepasses
            );
            $res['repasses']     += $sub['repasses'];
            $res['membro_secao'] += $sub['membro_secao'];
            $res['membros']      += $sub['membros'];
            $res['lider_secao']  += $sub['lider_secao'];
            $res['liderancas']   += $sub['liderancas'];
        }
    }

    if ($temCoordSecao) {
        $st = $pdo->prepare("DELETE FROM coordenador_secao WHERE coordenador_id = :id");
        $st->execute([':id' => $coordId]);
        $res['coord_secao'] += $st->rowCount();
    }

    if ($temCoord) {
        $st = $pdo->prepare("DELETE FROM coordenadores WHERE id = :id");
        $st->execute([':id' => $coordId]);
        $res['coordenadores'] += $st->rowCount();
    }

    return $res;
}

// ============================================================
// ENDPOINTS AJAX
// ============================================================
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!$__podeLimpar) {
            throw new Exception('Acesso negado. Apenas o administrador proprietário pode executar exclusões hierárquicas.');
        }

        $acao = $_GET['ajax'];

        // 1. LISTAR ÁRVORE COMPLETA (Coordenadores -> Lideranças -> Membros)
        if ($acao === 'arvore') {
            $anoFiltro  = (int)($_GET['ano'] ?? 0);
            $candFiltro = (int)($_GET['candidato'] ?? 0);

            $where  = [];
            $params = [];
            if ($anoFiltro > 0) {
                $where[] = "c.ano_campanha = :ano";
                $params[':ano'] = $anoFiltro;
            }
            if ($candFiltro > 0) {
                $where[] = "c.numero_candidato = :cand";
                $params[':cand'] = $candFiltro;
            }
            $sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

            // Campanhas disponíveis para filtro
            $campanhas = [];
            if ($temCoord) {
                $campanhas = $pdo->query("
                    SELECT DISTINCT ano_campanha, numero_candidato
                      FROM coordenadores
                     ORDER BY ano_campanha DESC, numero_candidato ASC
                ")->fetchAll();
            }

            // Coordenadores
            $coordenadores = [];
            if ($temCoord) {
                $sqlC = "
                    SELECT c.id, c.nome, c.telefone, c.numero_candidato, c.ano_campanha,
                           " . ($temCoordSecao ? "(SELECT COUNT(*) FROM coordenador_secao cs WHERE cs.coordenador_id = c.id)" : "0") . " AS qtd_secoes
                      FROM coordenadores c
                      $sqlWhere
                     ORDER BY c.ano_campanha DESC, c.numero_candidato ASC, c.nome ASC
                ";
                $st = $pdo->prepare($sqlC);
                $st->execute($params);
                $coordenadores = $st->fetchAll();
            }

            // Lideranças
            $liderancas = [];
            if ($temLiderancas) {
                $sqlL = "
                    SELECT l.id, l.coordenador_id, l.nome, l.telefone,
                           " . ($temLiderSecao ? "(SELECT COUNT(*) FROM lider_secao ls WHERE ls.lider_id = l.id)" : "0") . " AS qtd_secoes
                      FROM liderancas l
                      INNER JOIN coordenadores c ON c.id = l.coordenador_id
                      $sqlWhere
                     ORDER BY l.nome ASC
                ";
                $st = $pdo->prepare($sqlL);
                $st->execute($params);
                $liderancas = $st->fetchAll();
            }

            // Membros
            $membros = [];
            if ($temMembros && $temLiderancas) {
                $sqlM = "
                    SELECT m.id, m.lider_id, m.nome, m.apelido, m.comunidade_bairro, m.telefone, m.ativo,
                           " . ($temMembroSecao ? "(SELECT COUNT(*) FROM lideranca_membro_secao lms WHERE lms.membro_id = m.id)" : "0") . " AS qtd_secoes
                      FROM lideranca_membros m
                      INNER JOIN liderancas l ON l.id = m.lider_id
                      INNER JOIN coordenadores c ON c.id = l.coordenador_id
                      $sqlWhere
                     ORDER BY m.ativo DESC, m.nome ASC
                ";
                $st = $pdo->prepare($sqlM);
                $st->execute($params);
                $membros = $st->fetchAll();
            }

            // Monta estrutura em árvore
            $membrosPorLider = [];
            foreach ($membros as $m) {
                $membrosPorLider[(int)$m['lider_id']][] = $m;
            }

            $lideresPorCoord = [];
            foreach ($liderancas as $l) {
                $lid = (int)$l['id'];
                $l['membros'] = $membrosPorLider[$lid] ?? [];
                $lideresPorCoord[(int)$l['coordenador_id']][] = $l;
            }

            $arvore = [];
            foreach ($coordenadores as $c) {
                $cid = (int)$c['id'];
                $c['liderancas'] = $lideresPorCoord[$cid] ?? [];
                $arvore[] = $c;
            }

            echo json_encode([
                'ok'        => true,
                'campanhas' => $campanhas,
                'arvore'    => $arvore,
                'totais'    => [
                    'coordenadores' => count($coordenadores),
                    'liderancas'    => count($liderancas),
                    'membros'       => count($membros),
                ],
            ]);
            exit;
        }

        // 2. EXCLUIR UM MEMBRO (e suas seções delegadas)
        if ($acao === 'excluir_membro') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception('ID do membro inválido.');

            $pdo->beginTransaction();
            $res = excluirMembroHierarquico($pdo, $id, $temMembroSecao, $temMembros);
            $pdo->commit();

            echo json_encode([
                'ok'  => true,
                'msg' => "Membro excluído ({$res['membros']} membro, {$res['membro_secao']} vínculo(s) de seção).",
            ]);
            exit;
        }

        // 3. EXCLUIR UMA LIDERANÇA (e todos os seus membros e seções)
        if ($acao === 'excluir_lideranca') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception('ID da liderança inválido.');

            $pdo->beginTransaction();
            $res = excluirLiderancaHierarquica(
                $pdo, $id,
                $temMembroSecao, $temMembros, $temLiderSecao, $temLiderancas, $temRepasses
            );
            $pdo->commit();

            echo json_encode([
                'ok'  => true,
                'msg' => "Liderança excluída em cascata: {$res['liderancas']} liderança, {$res['membros']} membro(s), {$res['lider_secao']} seção(ões) da liderança e {$res['membro_secao']} delegação(ões).",
            ]);
            exit;
        }

        // 4. EXCLUIR UM COORDENADOR (e todas as suas lideranças, membros e seções)
        if ($acao === 'excluir_coordenador') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception('ID do coordenador inválido.');

            $pdo->beginTransaction();
            $res = excluirCoordenadorHierarquico(
                $pdo, $id,
                $temMembroSecao, $temMembros, $temLiderSecao, $temLiderancas, $temCoordSecao, $temCoord, $temRepasses
            );
            $pdo->commit();

            echo json_encode([
                'ok'  => true,
                'msg' => "Coordenador excluído em cascata: {$res['coordenadores']} coordenador, {$res['liderancas']} liderança(s), {$res['membros']} membro(s) e todos os vínculos de seções.",
            ]);
            exit;
        }

        // 5. LIMPAR TUDO (Geral ou Filtrado por Ano/Candidato)
        if ($acao === 'limpar_tudo') {
            $confirmacao = trim((string)($_POST['confirmacao'] ?? ''));
            if ($confirmacao !== 'LIMPAR TUDO') {
                throw new Exception('Digite exatamente "LIMPAR TUDO" para confirmar a operação.');
            }

            $anoFiltro  = (int)($_POST['ano'] ?? 0);
            $candFiltro = (int)($_POST['candidato'] ?? 0);

            $pdo->beginTransaction();

            $where  = [];
            $params = [];
            if ($anoFiltro > 0) {
                $where[] = "ano_campanha = :ano";
                $params[':ano'] = $anoFiltro;
            }
            if ($candFiltro > 0) {
                $where[] = "numero_candidato = :cand";
                $params[':cand'] = $candFiltro;
            }

            $tot = [
                'coordenadores' => 0,
                'liderancas'    => 0,
                'membros'       => 0,
                'secoes'        => 0,
            ];

            if ($where) {
                // Limpeza filtrada por campanha/candidato
                $stIds = $pdo->prepare("SELECT id FROM coordenadores WHERE " . implode(' AND ', $where));
                $stIds->execute($params);
                $cids = $stIds->fetchAll(PDO::FETCH_COLUMN);

                foreach ($cids as $cid) {
                    $sub = excluirCoordenadorHierarquico(
                        $pdo, (int)$cid,
                        $temMembroSecao, $temMembros, $temLiderSecao, $temLiderancas, $temCoordSecao, $temCoord, $temRepasses
                    );
                    $tot['coordenadores'] += $sub['coordenadores'];
                    $tot['liderancas']    += $sub['liderancas'];
                    $tot['membros']       += $sub['membros'];
                    $tot['secoes']        += ($sub['coord_secao'] + $sub['lider_secao'] + $sub['membro_secao']);
                }
            } else {
                // Limpeza total absoluta (ordem hierárquica reversa)
                if ($temRepasses) {
                    $pdo->exec("DELETE FROM repasses_financeiros");
                }
                if ($temMembroSecao) {
                    $tot['secoes'] += $pdo->exec("DELETE FROM lideranca_membro_secao");
                }
                if ($temMembros) {
                    $tot['membros'] += $pdo->exec("DELETE FROM lideranca_membros");
                }
                if ($temLiderSecao) {
                    $tot['secoes'] += $pdo->exec("DELETE FROM lider_secao");
                }
                if ($temLiderancas) {
                    $tot['liderancas'] += $pdo->exec("DELETE FROM liderancas");
                }
                if ($temCoordSecao) {
                    $tot['secoes'] += $pdo->exec("DELETE FROM coordenador_secao");
                }
                if ($temCoord) {
                    $tot['coordenadores'] += $pdo->exec("DELETE FROM coordenadores");
                }
            }

            $pdo->commit();

            // Reseta AUTO_INCREMENT apenas se a limpeza foi total
            if (!$where) {
                if ($temMembroSecao) @$pdo->exec("ALTER TABLE lideranca_membro_secao AUTO_INCREMENT = 1");
                if ($temMembros)     @$pdo->exec("ALTER TABLE lideranca_membros AUTO_INCREMENT = 1");
                if ($temLiderSecao)  @$pdo->exec("ALTER TABLE lider_secao AUTO_INCREMENT = 1");
                if ($temLiderancas)  @$pdo->exec("ALTER TABLE liderancas AUTO_INCREMENT = 1");
                if ($temCoordSecao)  @$pdo->exec("ALTER TABLE coordenador_secao AUTO_INCREMENT = 1");
                if ($temCoord)       @$pdo->exec("ALTER TABLE coordenadores AUTO_INCREMENT = 1");
            }

            echo json_encode([
                'ok'  => true,
                'msg' => "Limpeza concluída: {$tot['coordenadores']} coordenador(es), {$tot['liderancas']} liderança(s), {$tot['membros']} membro(s) e {$tot['secoes']} vínculo(s) de seções removidos.",
            ]);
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
<title>Limpeza Hierárquica — Coordenadores, Lideranças e Membros</title>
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
        border-left: 5px solid #dc3545;
    }
    .perfil-tag {
        font-size: 10px; padding: 2px 8px; border-radius: 8px;
        font-weight: bold; letter-spacing: .5px; background: #e6f0fa; color: #0069d9;
    }
    .perfil-tag.perfil-super { background: #dc3545; color: #fff; }
    .perfil-tag.perfil-admin { background: #fff3cd; color: #856404; }

    .cabecalho-pagina {
        background: #ffffff;
        border-left: 6px solid #dc3545;
        border-radius: 8px;
        padding: 16px 20px;
        box-shadow: 0 1px 4px rgba(0,0,0,.08);
        margin-bottom: 20px;
    }
    .cabecalho-pagina h1 {
        margin: 0 0 6px 0;
        font-size: 22px;
        color: #a71d2a;
    }
    .cabecalho-pagina p {
        margin: 0;
        font-size: 13.5px;
        color: #555;
    }

    /* KPIs */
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
        box-shadow: 0 1px 3px rgba(0,0,0,.1);
        min-width: 190px;
        flex: 1;
        border-left: 5px solid #0069d9;
    }
    .kpi .rotulo { font-size: 11.5px; text-transform: uppercase; color: #666; letter-spacing: .8px; font-weight: bold; }
    .kpi .valor  { font-size: 26px; font-weight: bold; color: #0069d9; margin-top: 4px; }
    .kpi.verde   { border-left-color: #28a745; } .kpi.verde .valor { color: #1e7e34; }
    .kpi.roxo    { border-left-color: #6f42c1; } .kpi.roxo .valor  { color: #59359a; }

    /* Barra de Filtro e Zona de Perigo (Limpar Tudo) */
    .painel-controle {
        background: #fff;
        border-radius: 8px;
        padding: 16px 20px;
        box-shadow: 0 1px 4px rgba(0,0,0,.08);
        margin-bottom: 20px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 14px;
    }
    .filtros {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
    }
    .filtros select, .filtros input[type=text] {
        padding: 8px 10px;
        border: 1px solid #ccc;
        border-radius: 4px;
        font-size: 13.5px;
    }

    .zona-perigo {
        background: #fff5f5;
        border: 1.5px solid #f5c2c7;
        border-radius: 8px;
        padding: 16px 20px;
        margin-bottom: 22px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 14px;
    }
    .zona-perigo .info h3 {
        margin: 0 0 4px 0;
        font-size: 15px;
        color: #a71d2a;
    }
    .zona-perigo .info p {
        margin: 0;
        font-size: 12.5px;
        color: #6c252c;
    }
    .zona-perigo .acoes-perigo {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }
    .zona-perigo input[type=text] {
        padding: 8px 10px;
        border: 1.5px solid #dc3545;
        border-radius: 4px;
        font-size: 13px;
        width: 170px;
        font-weight: bold;
        text-transform: uppercase;
    }

    /* Botões */
    .btn {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 7px 12px;
        border-radius: 4px;
        border: none;
        cursor: pointer;
        font-size: 12.5px;
        font-weight: bold;
        font-family: inherit;
        text-decoration: none;
    }
    .btn:disabled { opacity: .55; cursor: not-allowed; }
    .btn-sec      { background: #6c757d; color: #fff; } .btn-sec:hover { background: #5a6268; }
    .btn-danger   { background: #dc3545; color: #fff; } .btn-danger:hover { background: #b02a37; }
    .btn-warn     { background: #e67e22; color: #fff; } .btn-warn:hover { background: #ca6f1e; }
    .btn-roxo     { background: #6f42c1; color: #fff; } .btn-roxo:hover { background: #59359a; }
    .btn-mini     { padding: 4px 9px; font-size: 11.5px; }

    /* Árvore Hierárquica */
    .bloco-coord {
        background: #fff;
        border: 1px solid #d8dee9;
        border-left: 6px solid #0069d9;
        border-radius: 8px;
        margin-bottom: 16px;
        box-shadow: 0 1px 4px rgba(0,0,0,.06);
        overflow: hidden;
    }
    .coord-header {
        background: #eef5ff;
        padding: 12px 16px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        border-bottom: 1px solid #d6e4f7;
    }
    .coord-titulo {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
    }
    .coord-titulo strong {
        font-size: 15px;
        color: #004a99;
    }
    .badge {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 10px;
        font-size: 11px;
        font-weight: bold;
    }
    .badge-azul   { background: #d6e8ff; color: #0056b3; }
    .badge-verde  { background: #d4f5dd; color: #1c7a34; }
    .badge-roxo   { background: #ede5ff; color: #59359a; }
    .badge-cinza  { background: #eceff4; color: #4c566a; }

    .coord-body {
        padding: 12px 16px 14px 26px;
    }

    .bloco-lider {
        border: 1px solid #d9eedf;
        border-left: 5px solid #28a745;
        border-radius: 6px;
        margin-bottom: 10px;
        background: #fafdfb;
    }
    .lider-header {
        background: #eaf7ed;
        padding: 9px 14px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 8px;
        border-bottom: 1px solid #d4edda;
    }
    .lider-titulo {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }
    .lider-titulo strong {
        font-size: 14px;
        color: #1e7e34;
    }

    .lista-membros {
        padding: 8px 14px 10px 24px;
        display: flex;
        flex-direction: column;
        gap: 6px;
    }
    .item-membro {
        background: #ffffff;
        border: 1px solid #e6dff5;
        border-left: 4px solid #6f42c1;
        border-radius: 5px;
        padding: 7px 12px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 8px;
        font-size: 13px;
    }
    .vazio-msg {
        color: #888;
        font-style: italic;
        font-size: 12.5px;
        padding: 4px 0;
    }
    .alerta-status {
        padding: 10px 14px;
        border-radius: 6px;
        font-size: 13.5px;
        font-weight: bold;
        margin-bottom: 16px;
        display: none;
    }
    .alerta-ok   { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
    .alerta-erro { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
</style>
</head>
<body>

<div class="topo-acoes">
    <a href="index_card.php" class="link-voltar">&larr; Voltar ao Menu Principal</a>
    <button type="button" class="btn btn-sec" onclick="window.close();">✖ Fechar aba</button>
</div>

<div class="barra-usuario">
    <span>👤 Olá, <strong><?= htmlspecialchars($__u['nome'] ?? '—') ?></strong></span>
    <span class="perfil-tag <?= htmlspecialchars($__classePerfil) ?>"><?= htmlspecialchars($__rotuloPerfil) ?></span>
    <span style="color:#666;">Banco: <strong><?= htmlspecialchars($DB_NAME ?? '—') ?></strong></span>
</div>

<div class="cabecalho-pagina">
    <h1>🗑️ Gestão e Exclusão Hierárquica (Coordenadores &rarr; Lideranças &rarr; Membros)</h1>
    <p>A exclusão de qualquer nível superior remove automaticamente todos os níveis subordinados e seus vínculos de seções eleitorais.</p>
</div>

<?php if (!$__podeLimpar): ?>
    <div class="alerta-status alerta-erro" style="display:block;">
        ⛔ Acesso restrito: apenas o administrador proprietário (Superadmin) pode visualizar e executar esta rotina.
    </div>
<?php else: ?>

<div id="alerta-geral" class="alerta-status"></div>

<!-- KPIs -->
<div class="kpis">
    <div class="kpi">
        <div class="rotulo">1º Nível · Coordenadores</div>
        <div class="valor" id="kpi-coord">0</div>
    </div>
    <div class="kpi verde">
        <div class="rotulo">2º Nível · Lideranças</div>
        <div class="valor" id="kpi-lider">0</div>
    </div>
    <div class="kpi roxo">
        <div class="rotulo">3º Nível · Membros de Grupo</div>
        <div class="valor" id="kpi-membro">0</div>
    </div>
</div>

<!-- FILTROS -->
<div class="painel-controle">
    <div class="filtros">
        <label style="font-size:13px;font-weight:bold;">Filtrar Campanha:</label>
        <select id="filtro-campanha">
            <option value="">Todas as campanhas / candidatos</option>
        </select>

        <input type="text" id="filtro-busca" placeholder="Buscar coordenador, liderança ou membro..." style="width:270px;">
        <button type="button" class="btn btn-sec" id="btn-expandir">Expandir / Recolher Todos</button>
    </div>
</div>

<!-- ZONA DE PERIGO: LIMPAR TUDO -->
<div class="zona-perigo">
    <div class="info">
        <h3>⚠️ Limpeza Geral (Zerar Hierarquia)</h3>
        <p id="desc-limpar-tudo">
            Remove <strong>todos</strong> os Coordenadores, Lideranças, Membros de Grupo e seus vínculos de seções. Digite <strong>LIMPAR TUDO</strong> para liberar o botão.
        </p>
    </div>
    <div class="acoes-perigo">
        <input type="text" id="input-confirmar-limpeza" placeholder="LIMPAR TUDO" autocomplete="off">
        <button type="button" class="btn btn-danger" id="btn-limpar-tudo" disabled>
            🔥 Limpar Tudo
        </button>
    </div>
</div>

<!-- ÁRVORE HIERÁRQUICA -->
<div id="container-arvore">
    <div style="text-align:center;color:#777;padding:30px;">Carregando estrutura hierárquica...</div>
</div>

<script>
(function () {
    let dadosArvore = [];
    let tudoAberto  = true;

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, m => ({
            '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'
        }[m]));
    }

    function mostrarAlerta(msg, ok = true) {
        const el = document.getElementById('alerta-geral');
        el.textContent = (ok ? '✔ ' : '✘ ') + msg;
        el.className = 'alerta-status ' + (ok ? 'alerta-ok' : 'alerta-erro');
        el.style.display = 'block';
        el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    async function apiGet(url) {
        const resp = await fetch(url);
        const data = await resp.json();
        if (!resp.ok || !data.ok) throw new Error(data.msg || 'Erro na requisição');
        return data;
    }

    async function apiPost(url, fd) {
        const resp = await fetch(url, { method: 'POST', body: fd });
        const data = await resp.json();
        if (!resp.ok || !data.ok) throw new Error(data.msg || 'Erro na operação');
        return data;
    }

    function getFiltroCampanha() {
        const val = document.getElementById('filtro-campanha').value;
        if (!val) return { ano: 0, cand: 0 };
        const [ano, cand] = val.split(':');
        return { ano: Number(ano || 0), cand: Number(cand || 0) };
    }

    async function carregarArvore(atualizarSelect = false) {
        try {
            const { ano, cand } = getFiltroCampanha();
            const url = `limpar_equipe.php?ajax=arvore&ano=${ano}&candidato=${cand}`;
            const data = await apiGet(url);

            dadosArvore = data.arvore || [];

            document.getElementById('kpi-coord').textContent  = Number(data.totais.coordenadores || 0).toLocaleString('pt-BR');
            document.getElementById('kpi-lider').textContent  = Number(data.totais.liderancas || 0).toLocaleString('pt-BR');
            document.getElementById('kpi-membro').textContent = Number(data.totais.membros || 0).toLocaleString('pt-BR');

            if (atualizarSelect) {
                const sel = document.getElementById('filtro-campanha');
                const atual = sel.value;
                let opts = '<option value="">Todas as campanhas / candidatos</option>';
                (data.campanhas || []).forEach(cp => {
                    const v = cp.ano_campanha + ':' + cp.numero_candidato;
                    opts += `<option value="${esc(v)}">Ano ${esc(cp.ano_campanha)} · Candidato Nº ${esc(cp.numero_candidato)}</option>`;
                });
                sel.innerHTML = opts;
                sel.value = atual;
            }

            const desc = document.getElementById('desc-limpar-tudo');
            if (ano > 0 || cand > 0) {
                desc.innerHTML = `Remove todos os Coordenadores, Lideranças e Membros <strong>apenas da campanha filtrada (Ano ${ano} · Cand. ${cand})</strong>. Digite <strong>LIMPAR TUDO</strong> para liberar.`;
            } else {
                desc.innerHTML = `Remove <strong>todos</strong> os Coordenadores, Lideranças, Membros de Grupo e seus vínculos de seções de <strong>todas as campanhas</strong>. Digite <strong>LIMPAR TUDO</strong> para liberar.`;
            }

            renderizarArvore();
        } catch (err) {
            mostrarAlerta(err.message, false);
        }
    }

    function renderizarArvore() {
        const cont  = document.getElementById('container-arvore');
        const termo = document.getElementById('filtro-busca').value.toLowerCase().trim();

        if (!dadosArvore.length) {
            cont.innerHTML = '<div style="background:#fff;padding:30px;text-align:center;border-radius:8px;color:#777;">Nenhum coordenador, liderança ou membro encontrado.</div>';
            return;
        }

        let html = '';
        let exibidos = 0;

        dadosArvore.forEach(c => {
            const cMatch = !termo || (c.nome + ' ' + (c.telefone || '') + ' ' + c.numero_candidato).toLowerCase().includes(termo);

            let lideresFiltrados = [];
            (c.liderancas || []).forEach(l => {
                const lMatch = cMatch || (l.nome + ' ' + (l.telefone || '')).toLowerCase().includes(termo);
                const membrosFiltrados = (l.membros || []).filter(m =>
                    lMatch || (m.nome + ' ' + (m.apelido || '') + ' ' + (m.comunidade_bairro || '')).toLowerCase().includes(termo)
                );

                if (lMatch || membrosFiltrados.length > 0) {
                    lideresFiltrados.push({ ...l, membros: membrosFiltrados });
                }
            });

            if (!cMatch && lideresFiltrados.length === 0) return;
            exibidos++;

            const qtdLideres = (c.liderancas || []).length;
            const qtdMembrosTotal = (c.liderancas || []).reduce((acc, l) => acc + (l.membros || []).length, 0);

            html += `<div class="bloco-coord">
                <div class="coord-header">
                    <div class="coord-titulo">
                        <span class="badge badge-azul">COORDENADOR #${Number(c.id)}</span>
                        <strong>${esc(c.nome)}</strong>
                        <span class="badge badge-cinza">Ano ${esc(c.ano_campanha)} · Cand. ${esc(c.numero_candidato)}</span>
                        <span class="badge badge-verde">${qtdLideres} liderança(s)</span>
                        <span class="badge badge-roxo">${qtdMembrosTotal} membro(s)</span>
                    </div>
                    <div style="display:flex;gap:6px;">
                        <button type="button" class="btn btn-sec btn-mini btn-toggle-coord">▾ Ocultar/Mostrar</button>
                        <button type="button" class="btn btn-danger btn-mini"
                                data-acao="excluir_coordenador"
                                data-id="${Number(c.id)}"
                                data-nome="${esc(c.nome)}"
                                data-info="${qtdLideres} liderança(s) e ${qtdMembrosTotal} membro(s)">
                            🗑️ Excluir Coordenador
                        </button>
                    </div>
                </div>
                <div class="coord-body" style="display:${tudoAberto ? 'block' : 'none'};">`;

            if (!lideresFiltrados.length) {
                html += `<div class="vazio-msg">Nenhuma liderança subordinada a este coordenador.</div>`;
            } else {
                lideresFiltrados.forEach(l => {
                    const qtdM = (l.membros || []).length;
                    html += `<div class="bloco-lider">
                        <div class="lider-header">
                            <div class="lider-titulo">
                                <span class="badge badge-verde">LIDERANÇA #${Number(l.id)}</span>
                                <strong>${esc(l.nome)}</strong>
                                <span class="badge badge-cinza">${Number(l.qtd_secoes)} seção(ões)</span>
                                <span class="badge badge-roxo">${qtdM} membro(s)</span>
                            </div>
                            <div>
                                <button type="button" class="btn btn-warn btn-mini"
                                        data-acao="excluir_lideranca"
                                        data-id="${Number(l.id)}"
                                        data-nome="${esc(l.nome)}"
                                        data-info="${qtdM} membro(s) e ${Number(l.qtd_secoes)} seção(ões)">
                                    🗑️ Excluir Liderança
                                </button>
                            </div>
                        </div>
                        <div class="lista-membros">`;

                    if (!l.membros.length) {
                        html += `<div class="vazio-msg">Nenhum integrante cadastrado no grupo desta liderança.</div>`;
                    } else {
                        l.membros.forEach(m => {
                            html += `<div class="item-membro">
                                <div>
                                    <span class="badge badge-roxo">MEMBRO #${Number(m.id)}</span>
                                    <strong>${esc(m.nome)}</strong>
                                    ${m.apelido ? `<span style="color:#6f42c1;">(${esc(m.apelido)})</span>` : ''}
                                    ${m.comunidade_bairro ? ` · <span style="color:#555;">${esc(m.comunidade_bairro)}</span>` : ''}
                                    <span class="badge badge-cinza" style="margin-left:6px;">${Number(m.qtd_secoes)} seção(ões) delegada(s)</span>
                                </div>
                                <button type="button" class="btn btn-roxo btn-mini"
                                        data-acao="excluir_membro"
                                        data-id="${Number(m.id)}"
                                        data-nome="${esc(m.nome)}"
                                        data-info="${Number(m.qtd_secoes)} seção(ões) delegada(s)">
                                    🗑️ Excluir Membro
                                </button>
                            </div>`;
                        });
                    }

                    html += `</div></div>`;
                });
            }

            html += `</div></div>`;
        });

        if (exibidos === 0) {
            cont.innerHTML = '<div style="background:#fff;padding:30px;text-align:center;border-radius:8px;color:#777;">Nenhum resultado para o termo pesquisado.</div>';
        } else {
            cont.innerHTML = html;
        }
    }

    // Delegação de cliques na árvore
    document.getElementById('container-arvore').addEventListener('click', async function (e) {
        const toggle = e.target.closest('.btn-toggle-coord');
        if (toggle) {
            const body = toggle.closest('.bloco-coord').querySelector('.coord-body');
            body.style.display = (body.style.display === 'none') ? 'block' : 'none';
            return;
        }

        const btn = e.target.closest('button[data-acao]');
        if (!btn) return;

        const acao = btn.getAttribute('data-acao');
        const id   = btn.getAttribute('data-id');
        const nome = btn.getAttribute('data-nome');
        const info = btn.getAttribute('data-info');

        let textoConfirm = '';
        if (acao === 'excluir_coordenador') {
            textoConfirm = `EXCLUIR COORDENADOR "${nome}"?\n\nIsso removerá em cascata:\n• O coordenador\n• Todas as ${info} subordinados\n• Todos os vínculos de seções eleitorais\n\nEsta ação não pode ser desfeita.`;
        } else if (acao === 'excluir_lideranca') {
            textoConfirm = `EXCLUIR LIDERANÇA "${nome}"?\n\nIsso removerá em cascata:\n• A liderança\n• Todos os ${info} vinculados a ela\n\nEsta ação não pode ser desfeita.`;
        } else if (acao === 'excluir_membro') {
            textoConfirm = `EXCLUIR MEMBRO "${nome}"?\n\nIsso removerá o membro e suas ${info}.\n\nConfirmar exclusão?`;
        }

        if (!confirm(textoConfirm)) return;

        btn.disabled = true;
        try {
            const fd = new FormData();
            fd.append('id', id);
            const res = await apiPost(`limpar_equipe.php?ajax=${acao}`, fd);
            mostrarAlerta(res.msg, true);
            await carregarArvore(true);
        } catch (err) {
            mostrarAlerta(err.message, false);
            btn.disabled = false;
        }
    });

    // Filtros e Expandir/Recolher
    document.getElementById('filtro-campanha').addEventListener('change', () => carregarArvore(false));
    document.getElementById('filtro-busca').addEventListener('input', renderizarArvore);
    document.getElementById('btn-expandir').addEventListener('click', () => {
        tudoAberto = !tudoAberto;
        document.querySelectorAll('.coord-body').forEach(el => {
            el.style.display = tudoAberto ? 'block' : 'none';
        });
    });

    // Habilita botão Limpar Tudo somente ao digitar "LIMPAR TUDO"
    const inputConfirm = document.getElementById('input-confirmar-limpeza');
    const btnLimpar    = document.getElementById('btn-limpar-tudo');

    inputConfirm.addEventListener('input', function () {
        btnLimpar.disabled = (this.value.trim().toUpperCase() !== 'LIMPAR TUDO');
    });

    btnLimpar.addEventListener('click', async function () {
        const { ano, cand } = getFiltroCampanha();
        const escopo = (ano > 0 || cand > 0)
            ? `da campanha Ano ${ano} · Candidato ${cand}`
            : 'DE TODAS AS CAMPANHAS DO BANCO DE DADOS';

        if (!confirm(`ATENÇÃO MÁXIMA!\n\nVocê está prestes a apagar TODOS os Coordenadores, Lideranças, Membros e Vínculos de Seções ${escopo}.\n\nDeseja realmente continuar?`)) {
            return;
        }

        btnLimpar.disabled = true;
        try {
            const fd = new FormData();
            fd.append('confirmacao', inputConfirm.value.trim().toUpperCase());
            fd.append('ano', String(ano));
            fd.append('candidato', String(cand));

            const res = await apiPost('limpar_equipe.php?ajax=limpar_tudo', fd);
            inputConfirm.value = '';
            mostrarAlerta(res.msg, true);
            await carregarArvore(true);
        } catch (err) {
            mostrarAlerta(err.message, false);
            btnLimpar.disabled = false;
        }
    });

    // Inicializa
    carregarArvore(true);
})();
</script>

<?php endif; ?>
</body>
</html>