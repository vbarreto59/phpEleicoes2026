<?php
// ------------------------------------------------------------
// repasses_financeiros.php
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
// USUÁRIO LOGADO E PERMISSÃO
// ============================================================
$__u = usuarioLogado();
$__perfil = $__u['perfil'] ?? 'consulta';
$__rotuloPerfil = function_exists('rotuloPerfil') ? rotuloPerfil($__perfil) : strtoupper($__perfil);
$podeEditar = in_array($__perfil, ['superadmin', 'admin', 'editor', 'operador'], true) || ($__perfil !== 'consulta');

// ============================================================
// VERIFICA COLUNAS NECESSÁRIAS NAS TABELAS
// ============================================================
$colunaExiste          = false;
$temColNumeroVotos     = false;
$temColNomeCandResp    = false;

try {
    $colsCoordsAll = $pdo->query("SHOW COLUMNS FROM coordenadores")->fetchAll(PDO::FETCH_COLUMN);
    $colsLidsAll   = $pdo->query("SHOW COLUMNS FROM liderancas")->fetchAll(PDO::FETCH_COLUMN);

    $colunaExiste = in_array('valor_repassado', $colsCoordsAll, true)
                 && in_array('valor_repassado', $colsLidsAll, true);

    $colsVotos = $pdo->query("SHOW COLUMNS FROM votos")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($colsVotos as $colReal) {
        if (strcasecmp($colReal, 'numero') === 0) {
            $temColNumeroVotos = true;
        }
        if (strcasecmp($colReal, 'nomeCandidatoResp') === 0) {
            $temColNomeCandResp = true;
        }
    }
} catch (Exception $e) {
    $colunaExiste = false;
}

// ============================================================
// FUNÇÃO PARA CONVERTER VALOR MONETÁRIO BR -> FLOAT
// ============================================================
function parseValorBR($valor): float {
    $s = trim((string)$valor);
    if ($s === '') return 0.0;
    $s = preg_replace('/[^\d,.\-]/', '', $s);
    if (strpos($s, ',') !== false && strpos($s, '.') !== false) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } elseif (strpos($s, ',') !== false) {
        $s = str_replace(',', '.', $s);
    }
    return max(0.0, round((float)$s, 2));
}

// ============================================================
// AÇÕES POST: SALVAR REPASSES / VÍNCULOS OU EXCLUIR REGISTROS
// ============================================================
$msgSucesso = '';
$msgErro    = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $colunaExiste) {
    $acao = $_POST['acao'] ?? 'salvar';

    if (!$podeEditar) {
        $msgErro = 'Seu perfil não possui permissão para realizar alterações ou exclusões.';
    } elseif ($acao === 'excluir_coord') {
        $cidExcluir = (int)($_POST['excluir_id'] ?? 0);
        if ($cidExcluir > 0) {
            try {
                $pdo->beginTransaction();

                try {
                    $stmtDelLS = $pdo->prepare("
                        DELETE ls FROM lider_secao ls
                        INNER JOIN liderancas l ON l.id = ls.lider_id
                        WHERE l.coordenador_id = :cid
                    ");
                    $stmtDelLS->execute([':cid' => $cidExcluir]);
                } catch (Exception $eIgnore) {}

                $stmtDelLids = $pdo->prepare("DELETE FROM liderancas WHERE coordenador_id = :cid");
                $stmtDelLids->execute([':cid' => $cidExcluir]);
                $qtdLidsRemovidas = $stmtDelLids->rowCount();

                try {
                    $stmtDelCS = $pdo->prepare("DELETE FROM coordenador_secao WHERE coordenador_id = :cid");
                    $stmtDelCS->execute([':cid' => $cidExcluir]);
                } catch (Exception $eIgnore) {}

                $stmtDelC = $pdo->prepare("DELETE FROM coordenadores WHERE id = :cid");
                $stmtDelC->execute([':cid' => $cidExcluir]);

                $pdo->commit();
                $msgSucesso = "Coordenador excluído com sucesso"
                    . ($qtdLidsRemovidas > 0 ? " (junto com {$qtdLidsRemovidas} liderança(s) vinculada(s))." : ".");
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $msgErro = 'Erro ao excluir coordenador: ' . $e->getMessage();
            }
        }
    } elseif ($acao === 'excluir_lid') {
        $lidExcluir = (int)($_POST['excluir_id'] ?? 0);
        if ($lidExcluir > 0) {
            try {
                $pdo->beginTransaction();

                try {
                    $stmtDelLS = $pdo->prepare("DELETE FROM lider_secao WHERE lider_id = :lid");
                    $stmtDelLS->execute([':lid' => $lidExcluir]);
                } catch (Exception $eIgnore) {}

                $stmtDelL = $pdo->prepare("DELETE FROM liderancas WHERE id = :lid");
                $stmtDelL->execute([':lid' => $lidExcluir]);

                $pdo->commit();
                $msgSucesso = 'Liderança excluída com sucesso.';
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $msgErro = 'Erro ao excluir liderança: ' . $e->getMessage();
            }
        }
    } else {
        try {
            $pdo->beginTransaction();

            $repassesCoord   = $_POST['repasse_coord']   ?? [];
            $candidatosCoord = $_POST['candidato_coord'] ?? [];
            $repassesLid     = $_POST['repasse_lid']     ?? [];
            $atualizados     = 0;

            if (is_array($repassesCoord) && count($repassesCoord) > 0) {
                $stmtUpC = $pdo->prepare("
                    UPDATE coordenadores
                       SET valor_repassado  = :val,
                           numero_candidato = :num_cand
                     WHERE id = :id
                ");
                foreach ($repassesCoord as $id => $valStr) {
                    $idInt = (int)$id;
                    if ($idInt > 0) {
                        $rawCand     = trim((string)($candidatosCoord[$id] ?? ''));
                        $novoNumCand = ($rawCand !== '' && (int)$rawCand > 0) ? (int)$rawCand : null;

                        $stmtUpC->bindValue(':val', parseValorBR($valStr));
                        if ($novoNumCand === null) {
                            $stmtUpC->bindValue(':num_cand', null, PDO::PARAM_NULL);
                        } else {
                            $stmtUpC->bindValue(':num_cand', $novoNumCand, PDO::PARAM_INT);
                        }
                        $stmtUpC->bindValue(':id', $idInt, PDO::PARAM_INT);
                        $stmtUpC->execute();

                        $atualizados += $stmtUpC->rowCount();
                    }
                }
            }

            if (is_array($repassesLid) && count($repassesLid) > 0) {
                $stmtUpL = $pdo->prepare("UPDATE liderancas SET valor_repassado = :val WHERE id = :id");
                foreach ($repassesLid as $id => $valStr) {
                    $idInt = (int)$id;
                    if ($idInt > 0) {
                        $stmtUpL->execute([
                            ':val' => parseValorBR($valStr),
                            ':id'  => $idInt,
                        ]);
                        $atualizados += $stmtUpL->rowCount();
                    }
                }
            }

            $pdo->commit();
            $msgSucesso = "Alterações salvas com sucesso! ($atualizados registro(s) atualizado(s)).";
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $msgErro = 'Erro ao salvar alterações: ' . $e->getMessage();
        }
    }
}

// ============================================================
// FILTROS DE LISTAGEM
// ============================================================
$COLL          = 'utf8mb4_general_ci';
$numCandidato  = trim((string)($_GET['numero_candidato'] ?? ''));
$anoFiltro     = (int)($_GET['ano'] ?? 0);
$coordenadorId = (int)($_GET['coordenador_id'] ?? 0);
$somenteAtivos = (($_GET['ativos'] ?? '1') === '1');
$busca         = trim((string)($_GET['busca'] ?? ''));

$listaAnos = $pdo->query("
    SELECT DISTINCT ano FROM (
        SELECT ano_campanha AS ano FROM coordenadores WHERE ano_campanha IS NOT NULL AND ano_campanha > 0
        UNION
        SELECT DISTINCT ano FROM votos WHERE ano IS NOT NULL AND ano > 0
    ) t
    ORDER BY ano DESC
")->fetchAll(PDO::FETCH_COLUMN);

// ============================================================
// MAPA E LISTA DE CANDIDATOS:
// Cruza `coordenadores.numero_candidato` = `votos.numero`
// e pega o nome em `votos.nomeCandidatoResp`
// ============================================================
$listaCandidatos = [];
$mapaRotuloCand  = [];

$vNumExpr  = "TRIM(CAST(v.numero AS CHAR)) COLLATE $COLL";
$cNumExpr  = "TRIM(CAST(c.numero_candidato AS CHAR)) COLLATE $COLL";
$vNomeExpr = $temColNomeCandResp
    ? "TRIM(CAST(v.nomeCandidatoResp AS CHAR)) COLLATE $COLL"
    : "NULL";

$whereAnoV = ($anoFiltro > 0) ? "AND v.ano = :ano_v" : "";
$whereAnoC = ($anoFiltro > 0) ? "AND (c.ano_campanha = :ano_c OR c.ano_campanha IS NULL OR c.ano_campanha = 0)" : "";
$whereAtvC = $somenteAtivos ? "AND c.ativo = 1" : "";

if ($temColNumeroVotos) {
    $sqlCand = "
        SELECT
            nums.num AS numero_candidato,
            COALESCE(NULLIF(MAX($vNomeExpr), ''), '') AS nome_candidato,
            COUNT(DISTINCT c.id) AS qtd_coord
        FROM (
            SELECT DISTINCT $vNumExpr AS num
              FROM votos v
             WHERE v.numero IS NOT NULL
               AND TRIM(CAST(v.numero AS CHAR)) <> ''
               AND TRIM(CAST(v.numero AS CHAR)) <> '0'
               $whereAnoV
            UNION
            SELECT DISTINCT $cNumExpr AS num
              FROM coordenadores c
             WHERE c.numero_candidato IS NOT NULL
               AND c.numero_candidato > 0
               $whereAnoC
        ) nums
        LEFT JOIN votos v
               ON $vNumExpr = nums.num
              $whereAnoV
        LEFT JOIN coordenadores c
               ON $cNumExpr = nums.num
              $whereAnoC
              $whereAtvC
        GROUP BY nums.num
        ORDER BY
            CASE WHEN COALESCE(NULLIF(MAX($vNomeExpr), ''), '') = '' THEN 1 ELSE 0 END ASC,
            nome_candidato ASC,
            CAST(nums.num AS UNSIGNED) ASC
    ";
    $stmtCand = $pdo->prepare($sqlCand);
    $paramsCand = [];
    if ($anoFiltro > 0) {
        $paramsCand[':ano_v'] = $anoFiltro;
        $paramsCand[':ano_c'] = $anoFiltro;
    }
    $stmtCand->execute($paramsCand);
    $listaCandidatos = $stmtCand->fetchAll();
} else {
    $sqlCand = "
        SELECT
            $cNumExpr AS numero_candidato,
            '' AS nome_candidato,
            COUNT(DISTINCT c.id) AS qtd_coord
        FROM coordenadores c
        WHERE c.numero_candidato IS NOT NULL
          AND c.numero_candidato > 0
          $whereAnoC
        GROUP BY $cNumExpr
        ORDER BY c.numero_candidato ASC
    ";
    $stmtCand = $pdo->prepare($sqlCand);
    $paramsCand = ($anoFiltro > 0) ? [':ano_c' => $anoFiltro] : [];
    $stmtCand->execute($paramsCand);
    $listaCandidatos = $stmtCand->fetchAll();
}

foreach ($listaCandidatos as &$rowCand) {
    $numStr  = trim((string)$rowCand['numero_candidato']);
    $nomeStr = trim((string)$rowCand['nome_candidato']);

    if ($nomeStr === '' || $nomeStr === $numStr) {
        $rotulo = "Candidato Nº {$numStr}";
    } else {
        $rotulo = "{$numStr} — {$nomeStr}";
    }

    $rowCand['rotulo']       = $rotulo;
    $mapaRotuloCand[$numStr] = $rotulo;
}
unset($rowCand);

// Lista de coordenadores para select
$sqlCoordsSel = "SELECT id, nome FROM coordenadores WHERE 1=1";
$paramsSel    = [];
if ($somenteAtivos) {
    $sqlCoordsSel .= " AND ativo = 1";
}
if ($numCandidato !== '') {
    $sqlCoordsSel .= " AND numero_candidato = :num_cand";
    $paramsSel[':num_cand'] = (int)$numCandidato;
}
$sqlCoordsSel .= " ORDER BY nome ASC";
$stmtSel = $pdo->prepare($sqlCoordsSel);
$stmtSel->execute($paramsSel);
$listaCoordenadores = $stmtSel->fetchAll();

// ============================================================
// CARREGA COORDENADORES E SUAS LIDERANÇAS
// ============================================================
$grupos        = [];
$totalCoords   = 0.0;
$totalLids     = 0.0;
$qtdLiderancas = 0;

if ($colunaExiste) {
    $whereC  = [];
    $paramsC = [];

    if ($somenteAtivos) {
        $whereC[] = "c.ativo = 1";
    }
    if ($anoFiltro > 0) {
        $whereC[] = "(c.ano_campanha = :ano_c OR c.ano_campanha IS NULL OR c.ano_campanha = 0)";
        $paramsC[':ano_c'] = $anoFiltro;
    }
    if ($numCandidato !== '') {
        $whereC[] = "c.numero_candidato = :num_cand";
        $paramsC[':num_cand'] = (int)$numCandidato;
    }
    if ($coordenadorId > 0) {
        $whereC[] = "c.id = :cid";
        $paramsC[':cid'] = $coordenadorId;
    }
    if ($busca !== '') {
        $whereC[] = "(c.nome LIKE :b1 OR EXISTS (
            SELECT 1 FROM liderancas l2
             WHERE l2.coordenador_id = c.id
               AND l2.nome LIKE :b2
               " . ($somenteAtivos ? "AND l2.ativo = 1" : "") . "
        ))";
        $paramsC[':b1'] = '%' . $busca . '%';
        $paramsC[':b2'] = '%' . $busca . '%';
    }

    $sqlWhereC = $whereC ? 'WHERE ' . implode(' AND ', $whereC) : '';

    // Join direto `coordenadores.numero_candidato` = `votos.numero` para obter `votos.nomeCandidatoResp`
    $joinVotosCoord = ($temColNumeroVotos && $temColNomeCandResp)
        ? "LEFT JOIN (
               SELECT TRIM(CAST(numero AS CHAR)) COLLATE $COLL AS num_voto,
                      MAX(NULLIF(TRIM(nomeCandidatoResp), '')) AS nome_cand_voto
                 FROM votos
                WHERE numero IS NOT NULL
                  AND TRIM(CAST(numero AS CHAR)) <> ''
                GROUP BY TRIM(CAST(numero AS CHAR)) COLLATE $COLL
           ) vc ON vc.num_voto = $cNumExpr"
        : "";

    $selectNomeCandVoto = ($temColNumeroVotos && $temColNomeCandResp)
        ? "COALESCE(vc.nome_cand_voto, '') AS nome_cand_voto,"
        : "'' AS nome_cand_voto,";

    $stmtC = $pdo->prepare("
        SELECT
            c.id,
            c.nome,
            COALESCE(CAST(c.numero_candidato AS CHAR), '') AS numero_candidato,
            $selectNomeCandVoto
            c.ano_campanha,
            c.ativo,
            COALESCE(c.expectativa_votos, 0) AS expectativa_votos,
            COALESCE(c.valor_repassado, 0) AS valor_repassado
        FROM coordenadores c
        $joinVotosCoord
        $sqlWhereC
        ORDER BY c.nome ASC
    ");
    $stmtC->execute($paramsC);
    $coordsRows = $stmtC->fetchAll();

    foreach ($coordsRows as $cRow) {
        $cid      = (int)$cRow['id'];
        $numC     = trim((string)($cRow['numero_candidato'] ?? ''));
        $nomeCand = trim((string)($cRow['nome_cand_voto'] ?? ''));

        if ($numC === '') {
            $cRow['rotulo_candidato'] = '—';
        } elseif ($nomeCand !== '' && $nomeCand !== $numC) {
            $cRow['rotulo_candidato'] = "{$numC} — {$nomeCand}";
        } elseif (isset($mapaRotuloCand[$numC])) {
            $cRow['rotulo_candidato'] = $mapaRotuloCand[$numC];
        } else {
            $cRow['rotulo_candidato'] = "Candidato Nº {$numC}";
        }

        $grupos[$cid] = [
            'coord'      => $cRow,
            'liderancas' => [],
        ];
        $totalCoords += (float)$cRow['valor_repassado'];
    }

    if (count($grupos) > 0) {
        $idsC = array_keys($grupos);
        $inPlaceholders = implode(',', array_fill(0, count($idsC), '?'));
        $sqlL = "
            SELECT
                l.id,
                l.coordenador_id,
                l.nome,
                l.ativo,
                COALESCE(l.expectativa_votos, 0) AS expectativa_votos,
                COALESCE(l.valor_repassado, 0) AS valor_repassado
            FROM liderancas l
            WHERE l.coordenador_id IN ($inPlaceholders)
            " . ($somenteAtivos ? "AND l.ativo = 1" : "") . "
            ORDER BY l.nome ASC
        ";
        $stmtL = $pdo->prepare($sqlL);
        $stmtL->execute($idsC);

        foreach ($stmtL->fetchAll() as $lRow) {
            $cid = (int)$lRow['coordenador_id'];
            if (isset($grupos[$cid])) {
                $grupos[$cid]['liderancas'][] = $lRow;
                $totalLids += (float)$lRow['valor_repassado'];
                $qtdLiderancas++;
            }
        }
    }
}

$totalGeral = $totalCoords + $totalLids;
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Repasses Financeiros — Coordenadores e Lideranças</title>
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
<style>
    * { box-sizing: border-box; }
    body { font-family: Arial, sans-serif; margin: 20px; background: #f5f7fa; color: #333; }
    h1 { color: #333; margin: 0 0 6px; font-size: 24px; }
    .subtitulo { color: #666; font-size: 13.5px; margin-bottom: 18px; }

    .topo-links {
        display: flex; justify-content: space-between; align-items: center;
        flex-wrap: wrap; gap: 10px; margin-bottom: 14px;
    }
    .link-voltar { color: #0069d9; text-decoration: none; font-size: 14px; margin-right: 14px; }
    .link-voltar:hover { text-decoration: underline; }

    .barra-usuario {
        background: #fff; padding: 10px 16px; border-radius: 8px;
        box-shadow: 0 1px 3px rgba(0,0,0,.08);
        display: flex; align-items: center; gap: 12px; flex-wrap: wrap;
        font-size: 13.5px; margin-bottom: 18px;
        border-left: 5px solid #0d9488;
    }
    .perfil-tag {
        font-size: 10px; padding: 2px 8px; border-radius: 8px;
        font-weight: bold; letter-spacing: .5px;
        background: #e6f7f5; color: #0f766e;
    }

    .alerta {
        padding: 13px 16px; border-radius: 6px; margin-bottom: 18px;
        font-size: 14px; border-left: 5px solid #dc3545; background: #f8d7da; color: #721c24;
    }
    .alerta.sucesso {
        border-left-color: #28a745; background: #d4edda; color: #155724;
    }
    .alerta pre {
        background: #fff; padding: 10px; border-radius: 4px;
        margin: 8px 0 0; font-size: 12.5px; overflow-x: auto; color: #333;
    }

    .kpis {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
        gap: 14px;
        margin-bottom: 20px;
    }
    .kpi {
        background: #fff; border-radius: 8px; padding: 14px 18px;
        box-shadow: 0 1px 3px rgba(0,0,0,.08);
        border-left: 5px solid #0069d9;
    }
    .kpi .rotulo { font-size: 11px; text-transform: uppercase; color: #666; letter-spacing: .7px; }
    .kpi .valor  { font-size: 22px; font-weight: bold; color: #0069d9; margin-top: 4px; }
    .kpi .sub    { font-size: 11.5px; color: #888; margin-top: 3px; }
    .kpi.roxo    { border-left-color: #6f42c1; } .kpi.roxo .valor  { color: #6f42c1; }
    .kpi.teal    { border-left-color: #0d9488; } .kpi.teal .valor  { color: #0d9488; }

    .card-filtro {
        background: #fff; padding: 14px 18px; border-radius: 8px;
        box-shadow: 0 1px 3px rgba(0,0,0,.08); margin-bottom: 18px;
        display: flex; flex-wrap: wrap; align-items: center; gap: 10px;
    }
    .card-filtro label { font-size: 13px; font-weight: bold; color: #444; }
    .card-filtro input[type="text"],
    .card-filtro select {
        padding: 7px 10px; border: 1px solid #ccc; border-radius: 5px; font-size: 13.5px;
    }
    .select2-container--default .select2-selection--single {
        height: 34px; padding: 2px 6px; border: 1px solid #ccc; border-radius: 5px;
    }
    .select2-container--default .select2-selection--single .select2-selection__rendered {
        line-height: 28px; font-size: 13.5px;
    }
    .select2-container--default .select2-selection--single .select2-selection__arrow {
        height: 32px;
    }
    #numero_candidato + .select2-container { min-width: 310px; max-width: 440px; }
    #coordenador_id + .select2-container { min-width: 200px; max-width: 280px; }

    .btn {
        padding: 8px 14px; border-radius: 5px; border: none; cursor: pointer;
        font-size: 13.5px; font-weight: bold; text-decoration: none;
        display: inline-flex; align-items: center; gap: 6px;
    }
    .btn-azul  { background: #0069d9; color: #fff; }
    .btn-azul:hover  { background: #0053b3; }
    .btn-verde { background: #28a745; color: #fff; }
    .btn-verde:hover { background: #218838; }
    .btn-cinza { background: #6c757d; color: #fff; }
    .btn-cinza:hover { background: #5a6268; }
    .btn-excluir {
        padding: 5px 10px;
        font-size: 12px;
        background: #fff;
        color: #dc3545;
        border: 1px solid #dc3545;
        border-radius: 5px;
        cursor: pointer;
        font-weight: bold;
        display: inline-flex;
        align-items: center;
        gap: 4px;
        transition: background .15s, color .15s;
    }
    .btn-excluir:hover {
        background: #dc3545;
        color: #fff;
    }

    .tabela-wrap {
        background: #fff; border-radius: 8px;
        box-shadow: 0 1px 4px rgba(0,0,0,.08); overflow-x: auto;
    }
    table { width: 100%; border-collapse: collapse; }
    th, td { padding: 10px 12px; border-bottom: 1px solid #e9ecef; text-align: left; font-size: 13.5px; vertical-align: middle; }
    th { background: #0d9488; color: #fff; font-size: 12px; text-transform: uppercase; letter-spacing: .4px; white-space: nowrap; }

    tr.linha-coord td { background: #f0f9ff; border-top: 2px solid #bae6fd; }
    tr.linha-lid td   { background: #fff; }
    tr.linha-sub td   { background: #f1f5f9; font-weight: bold; border-bottom: 3px solid #cbd5e1; color: #1e293b; }

    .num { text-align: right; white-space: nowrap; }
    .centro { text-align: center; white-space: nowrap; }

    .tipo-badge {
        display: inline-block; padding: 3px 9px; border-radius: 10px;
        font-size: 11px; font-weight: bold; text-transform: uppercase;
    }
    .tipo-coord { background: #d0e4fb; color: #004a99; }
    .tipo-lid   { background: #ede8fb; color: #5a2ca0; }

    .select-candidato-linha {
        width: 100%;
        min-width: 240px;
        max-width: 340px;
        padding: 5px 8px;
        border: 1px solid #cbd5e1;
        border-radius: 5px;
        font-size: 12.5px;
        background: #fff;
        color: #1e293b;
    }
    .select-candidato-linha + .select2-container {
        min-width: 240px;
        max-width: 340px;
    }
    .select-candidato-linha + .select2-container .select2-selection--single {
        height: 31px;
        padding: 1px 6px;
    }
    .select-candidato-linha + .select2-container .select2-selection__rendered {
        line-height: 27px;
        font-size: 12.5px;
    }
    .select-candidato-linha + .select2-container .select2-selection__arrow {
        height: 29px;
    }

    .input-moeda {
        width: 145px;
        padding: 6px 10px;
        border: 1px solid #cbd5e1;
        border-radius: 5px;
        text-align: right;
        font-size: 14px;
        font-weight: bold;
        color: #0f172a;
    }
    .input-moeda:focus {
        outline: none;
        border-color: #0d9488;
        box-shadow: 0 0 0 2px rgba(13, 148, 136, .18);
    }

    .barra-salvar {
        display: flex; justify-content: space-between; align-items: center;
        flex-wrap: wrap; gap: 12px;
        background: #fff; padding: 14px 18px; border-radius: 8px;
        box-shadow: 0 1px 4px rgba(0,0,0,.08); margin-top: 16px;
        position: sticky; bottom: 12px; z-index: 50;
        border: 1px solid #cbd5e1;
    }
</style>
</head>
<body>

<div class="topo-links">
    <div>
        <a href="index.php" class="link-voltar">&larr; Voltar ao menu</a>
        <a href="relatorio_desempenho_fin.php" class="link-voltar">📈 Ir para Relatório de Desempenho Financeiro</a>
    </div>
</div>

<h1>💰 Repasses Financeiros — Coordenadores e Lideranças</h1>
<div class="subtitulo">
    Informe ou atualize o valor repassado, altere o <strong>Candidato vinculado</strong> a cada Coordenador ou exclua registros quando necessário.
</div>

<div class="barra-usuario">
    <span>👤 <strong><?= htmlspecialchars($__u['nome'] ?? '—') ?></strong></span>
    <span class="perfil-tag"><?= htmlspecialchars($__rotuloPerfil) ?></span>
</div>

<?php if ($msgSucesso !== ''): ?>
    <div class="alerta sucesso">✅ <?= htmlspecialchars($msgSucesso) ?></div>
<?php endif; ?>
<?php if ($msgErro !== ''): ?>
    <div class="alerta">❌ <?= htmlspecialchars($msgErro) ?></div>
<?php endif; ?>

<?php if (!$colunaExiste): ?>
    <div class="alerta">
        <strong>Coluna <code>valor_repassado</code> não encontrada no banco de dados.</strong>
        Execute o SQL abaixo no phpMyAdmin antes de utilizar esta tela:
        <pre>ALTER TABLE coordenadores ADD COLUMN valor_repassado DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER expectativa_votos;
ALTER TABLE liderancas    ADD COLUMN valor_repassado DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER expectativa_votos;</pre>
    </div>
<?php else: ?>

    <!-- KPIs -->
    <div class="kpis">
        <div class="kpi">
            <div class="rotulo">Total Coordenadores</div>
            <div class="valor" id="kpi-coord">R$ <?= number_format($totalCoords, 2, ',', '.') ?></div>
            <div class="sub"><?= count($grupos) ?> coordenador(es) exibido(s)</div>
        </div>
        <div class="kpi roxo">
            <div class="rotulo">Total Lideranças</div>
            <div class="valor" id="kpi-lid">R$ <?= number_format($totalLids, 2, ',', '.') ?></div>
            <div class="sub"><?= $qtdLiderancas ?> liderança(s) exibida(s)</div>
        </div>
        <div class="kpi teal">
            <div class="rotulo">Total Geral Repassado</div>
            <div class="valor" id="kpi-geral">R$ <?= number_format($totalGeral, 2, ',', '.') ?></div>
            <div class="sub">Soma dos valores filtrados</div>
        </div>
    </div>

    <!-- Filtros -->
    <form method="get" action="repasses_financeiros.php" class="card-filtro">
        <label for="ano">Ano:</label>
        <select name="ano" id="ano">
            <option value="0">Todos os anos</option>
            <?php foreach ($listaAnos as $a): ?>
                <option value="<?= (int)$a ?>" <?= $anoFiltro === (int)$a ? 'selected' : '' ?>>
                    <?= (int)$a ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="numero_candidato">Candidato:</label>
        <select name="numero_candidato" id="numero_candidato">
            <option value="">Todos os candidatos</option>
            <?php foreach ($listaCandidatos as $cand):
                $numC   = (string)$cand['numero_candidato'];
                $rotulo = (string)$cand['rotulo'];
                $qtdC   = (int)($cand['qtd_coord'] ?? 0);
            ?>
                <option value="<?= htmlspecialchars($numC) ?>" <?= $numCandidato === $numC ? 'selected' : '' ?>>
                    <?= htmlspecialchars($rotulo . ' (' . $qtdC . ' coord.)') ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="coordenador_id">Coordenador:</label>
        <select name="coordenador_id" id="coordenador_id">
            <option value="0">Todos os coordenadores</option>
            <?php foreach ($listaCoordenadores as $cs): ?>
                <option value="<?= (int)$cs['id'] ?>" <?= $coordenadorId === (int)$cs['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($cs['nome']) ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="busca">Buscar:</label>
        <input type="text" name="busca" id="busca" value="<?= htmlspecialchars($busca) ?>" placeholder="Nome...">

        <label style="font-weight:normal; cursor:pointer;">
            <input type="checkbox" name="ativos" value="1" <?= $somenteAtivos ? 'checked' : '' ?>>
            Ativos
        </label>

        <button type="submit" class="btn btn-azul">🔎 Filtrar</button>
        <a href="repasses_financeiros.php" class="btn btn-cinza">Limpar</a>
    </form>

    <!-- Formulário de Edição em Lote e Exclusão -->
    <form method="post" action="repasses_financeiros.php?<?= htmlspecialchars(http_build_query($_GET)) ?>" id="form-repasses">
        <input type="hidden" name="acao" id="campo-acao" value="salvar">
        <input type="hidden" name="excluir_id" id="campo-excluir-id" value="">

        <div class="tabela-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width:50px;">#</th>
                        <th style="width:120px;">Papel</th>
                        <th>Nome</th>
                        <th style="min-width:250px;">Candidato / Vínculo</th>
                        <th class="num">Meta Votos</th>
                        <th class="num" style="width:185px;">Valor Repassado (R$)</th>
                        <?php if ($podeEditar): ?>
                            <th class="centro" style="width:105px;">Ações</th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$grupos): ?>
                        <tr>
                            <td colspan="<?= $podeEditar ? 7 : 6 ?>" style="text-align:center; padding:26px; color:#777;">
                                Nenhum coordenador ou liderança encontrado para os filtros selecionados.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php $idx = 1; foreach ($grupos as $cid => $g):
                            $c    = $g['coord'];
                            $lids = $g['liderancas'];
                            $numAtualCoord = trim((string)($c['numero_candidato'] ?? ''));
                            $subEquipe = (float)$c['valor_repassado'];
                            foreach ($lids as $l) {
                                $subEquipe += (float)$l['valor_repassado'];
                            }
                        ?>
                            <tr class="linha-coord" data-grupo="<?= $cid ?>">
                                <td><strong><?= $idx ?></strong></td>
                                <td><span class="tipo-badge tipo-coord">Coordenador</span></td>
                                <td>
                                    <strong>👔 <?= htmlspecialchars($c['nome']) ?></strong>
                                    <?php if ((int)$c['ativo'] === 0): ?>
                                        <span style="font-size:11px; color:#dc3545;">(Inativo)</span>
                                    <?php endif; ?>
                                    <?php if (!empty($c['ano_campanha'])): ?>
                                        <div style="font-size:11px; color:#64748b; margin-top:2px;">
                                            Campanha: <?= (int)$c['ano_campanha'] ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($podeEditar): ?>
                                        <select
                                            name="candidato_coord[<?= (int)$c['id'] ?>]"
                                            class="select-candidato-linha js-select2-cand"
                                            title="Alterar candidato vinculado a este coordenador"
                                        >
                                            <option value="">— Sem candidato vinculado —</option>
                                            <?php
                                            $encontrouAtual = ($numAtualCoord === '');
                                            foreach ($listaCandidatos as $candOpt):
                                                $optNum    = (string)$candOpt['numero_candidato'];
                                                $optRotulo = (string)$candOpt['rotulo'];
                                                $sel       = ($numAtualCoord !== '' && $numAtualCoord === $optNum);
                                                if ($sel) $encontrouAtual = true;
                                            ?>
                                                <option value="<?= htmlspecialchars($optNum) ?>" <?= $sel ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($optRotulo) ?>
                                                </option>
                                            <?php endforeach; ?>
                                            <?php if (!$encontrouAtual): ?>
                                                <option value="<?= htmlspecialchars($numAtualCoord) ?>" selected>
                                                    <?= htmlspecialchars('Candidato Nº ' . $numAtualCoord) ?>
                                                </option>
                                            <?php endif; ?>
                                        </select>
                                    <?php else: ?>
                                        <span style="font-size:12px; color:#555;">
                                            <?= htmlspecialchars($c['rotulo_candidato']) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= (int)$c['expectativa_votos'] > 0 ? number_format((int)$c['expectativa_votos'], 0, ',', '.') : '—' ?></td>
                                <td class="num">
                                    <input
                                        type="text"
                                        class="input-moeda campo-repasse"
                                        data-tipo="coord"
                                        data-grupo="<?= $cid ?>"
                                        name="repasse_coord[<?= (int)$c['id'] ?>]"
                                        value="<?= number_format((float)$c['valor_repassado'], 2, ',', '.') ?>"
                                        <?= $podeEditar ? '' : 'readonly' ?>
                                    >
                                </td>
                                <?php if ($podeEditar): ?>
                                    <td class="centro">
                                        <button
                                            type="button"
                                            class="btn-excluir"
                                            onclick="confirmarExclusao('excluir_coord', <?= (int)$c['id'] ?>, <?= htmlspecialchars(json_encode($c['nome']), ENT_QUOTES, 'UTF-8') ?>, <?= count($lids) ?>)"
                                            title="Excluir coordenador"
                                        >
                                            🗑️ Excluir
                                        </button>
                                    </td>
                                <?php endif; ?>
                            </tr>

                            <?php $idxL = 1; foreach ($lids as $l): ?>
                                <tr class="linha-lid" data-grupo="<?= $cid ?>">
                                    <td style="color:#888; font-size:12px;"><?= $idx . '.' . $idxL++ ?></td>
                                    <td><span class="tipo-badge tipo-lid">Liderança</span></td>
                                    <td style="padding-left:28px;">
                                        <span style="color:#8b5cf6; font-weight:bold;">↳</span>
                                        <?= htmlspecialchars($l['nome']) ?>
                                        <?php if ((int)$l['ativo'] === 0): ?>
                                            <span style="font-size:11px; color:#dc3545;">(Inativo)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span style="font-size:12px; color:#777;">Coord.: <?= htmlspecialchars($c['nome']) ?></span>
                                    </td>
                                    <td class="num"><?= (int)$l['expectativa_votos'] > 0 ? number_format((int)$l['expectativa_votos'], 0, ',', '.') : '—' ?></td>
                                    <td class="num">
                                        <input
                                            type="text"
                                            class="input-moeda campo-repasse"
                                            data-tipo="lid"
                                            data-grupo="<?= $cid ?>"
                                            name="repasse_lid[<?= (int)$l['id'] ?>]"
                                            value="<?= number_format((float)$l['valor_repassado'], 2, ',', '.') ?>"
                                            <?= $podeEditar ? '' : 'readonly' ?>
                                        >
                                    </td>
                                    <?php if ($podeEditar): ?>
                                        <td class="centro">
                                            <button
                                                type="button"
                                                class="btn-excluir"
                                                onclick="confirmarExclusao('excluir_lid', <?= (int)$l['id'] ?>, <?= htmlspecialchars(json_encode($l['nome']), ENT_QUOTES, 'UTF-8') ?>, 0)"
                                                title="Excluir liderança"
                                            >
                                                🗑️ Excluir
                                            </button>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>

                            <tr class="linha-sub">
                                <td colspan="5">
                                    Subtotal — Equipe <?= htmlspecialchars($c['nome']) ?>
                                    <span style="font-weight:normal; font-size:12px; color:#64748b;">
                                        (Coordenador + <?= count($lids) ?> liderança(s))
                                    </span>
                                </td>
                                <td class="num" id="sub-grupo-<?= $cid ?>">
                                    R$ <?= number_format($subEquipe, 2, ',', '.') ?>
                                </td>
                                <?php if ($podeEditar): ?>
                                    <td></td>
                                <?php endif; ?>
                            </tr>
                        <?php $idx++; endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($grupos && $podeEditar): ?>
            <div class="barra-salvar">
                <div style="font-size:13.5px; color:#475569;">
                    Total atualizado em tela: <strong id="rodape-total" style="color:#0f766e; font-size:15px;">R$ <?= number_format($totalGeral, 2, ',', '.') ?></strong>
                </div>
                <button type="submit" class="btn btn-verde" onclick="document.getElementById('campo-acao').value='salvar';">💾 Salvar Alterações</button>
            </div>
        <?php endif; ?>
    </form>

<?php endif; ?>

<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/i18n/pt-BR.js"></script>
<script>
function confirmarExclusao(acao, id, nome, qtdLids) {
    let msg = '';
    if (acao === 'excluir_coord') {
        msg = 'Tem certeza que deseja EXCLUIR o coordenador "' + nome + '"?';
        if (qtdLids > 0) {
            msg += '\n\nATENÇÃO: As ' + qtdLids + ' liderança(s) e seções vinculadas a este coordenador também serão excluídas permanentemente!';
        } else {
            msg += '\n\nAs seções vinculadas a este coordenador também serão removidas.';
        }
    } else {
        msg = 'Tem certeza que deseja EXCLUIR a liderança "' + nome + '"?\n\nAs seções vinculadas a esta liderança também serão removidas.';
    }

    if (!confirm(msg)) return;

    document.getElementById('campo-acao').value = acao;
    document.getElementById('campo-excluir-id').value = id;
    document.getElementById('form-repasses').submit();
}

(function () {
    if (typeof jQuery !== 'undefined' && typeof jQuery.fn.select2 !== 'undefined') {
        function removerAcentos(s) {
            return s.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
        }
        function matcherSemAcento(params, data) {
            if (jQuery.trim(params.term) === '') return data;
            const termo = removerAcentos(params.term.toLowerCase());
            const texto = removerAcentos((data.text || '').toLowerCase());
            return texto.indexOf(termo) > -1 ? data : null;
        }
        jQuery('#numero_candidato').select2({
            language: 'pt-BR',
            placeholder: 'Buscar candidato por número ou nome...',
            allowClear: true,
            width: 'resolve',
            matcher: matcherSemAcento
        });
        jQuery('#coordenador_id').select2({
            language: 'pt-BR',
            placeholder: 'Buscar coordenador...',
            allowClear: true,
            width: 'resolve',
            matcher: matcherSemAcento
        });
        jQuery('.js-select2-cand').select2({
            language: 'pt-BR',
            width: 'resolve',
            matcher: matcherSemAcento
        });
    }

    function parseBR(str) {
        let s = String(str || '').replace(/[^\d,.\-]/g, '');
        if (!s) return 0;
        if (s.includes(',') && s.includes('.')) {
            s = s.replace(/\./g, '').replace(',', '.');
        } else if (s.includes(',')) {
            s = s.replace(',', '.');
        }
        const n = parseFloat(s);
        return isNaN(n) || n < 0 ? 0 : n;
    }

    function fmtBR(val) {
        return val.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function recalcularTotais() {
        let totCoord = 0;
        let totLid   = 0;
        const grupos = {};

        document.querySelectorAll('.campo-repasse').forEach(inp => {
            const v = parseBR(inp.value);
            const tipo = inp.dataset.tipo;
            const gid  = inp.dataset.grupo;
            if (tipo === 'coord') totCoord += v;
            else totLid += v;
            grupos[gid] = (grupos[gid] || 0) + v;
        });

        Object.keys(grupos).forEach(gid => {
            const el = document.getElementById('sub-grupo-' + gid);
            if (el) el.textContent = 'R$ ' + fmtBR(grupos[gid]);
        });

        const totGeral = totCoord + totLid;
        const elC = document.getElementById('kpi-coord');
        const elL = document.getElementById('kpi-lid');
        const elG = document.getElementById('kpi-geral');
        const elR = document.getElementById('rodape-total');

        if (elC) elC.textContent = 'R$ ' + fmtBR(totCoord);
        if (elL) elL.textContent = 'R$ ' + fmtBR(totLid);
        if (elG) elG.textContent = 'R$ ' + fmtBR(totGeral);
        if (elR) elR.textContent = 'R$ ' + fmtBR(totGeral);
    }

    document.querySelectorAll('.campo-repasse').forEach(inp => {
        inp.addEventListener('input', recalcularTotais);
        inp.addEventListener('blur', function () {
            this.value = fmtBR(parseBR(this.value));
            recalcularTotais();
        });
    });
})();
</script>

</body>
</html>