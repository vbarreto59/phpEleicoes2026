<?php
// ------------------------------------------------------------
// relatorio_desempenho.php — Ajustado para Equipes, Membros e Urnas x Meta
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

// ---------- colunas de votos ----------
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
        $field = $c['Field']; $type = strtolower($c['Type']);
        if (in_array($field, ['numeroZona','numeroSecao','id'], true)) continue;
        if (str_contains($type,'int')||str_contains($type,'decimal')
            ||str_contains($type,'float')||str_contains($type,'double')) {
            $COL_VOTOS = $field; break;
        }
    }
}
if ($COL_VOTOS === null) die("Não foi possível detectar a coluna de votos em `votos`.");

$temTipoVotavel   = in_array('cdTipoVotavel',  $colunasVotos, true);
$temCargoPergunta = in_array('cargoPergunta', $colunasVotos, true);

// ---------- colunas de coordenadores ----------
$colunasCoord = [];
foreach ($pdo->query("SHOW COLUMNS FROM coordenadores") as $c) $colunasCoord[] = $c['Field'];
$temNumeroCandCoord  = in_array('numero_candidato',  $colunasCoord, true);
$temAnoCampanha      = in_array('ano_campanha',      $colunasCoord, true);
$temExpectativaCoord = in_array('expectativa_votos', $colunasCoord, true);

// ---------- colunas de liderancas ----------
$colunasLider = [];
foreach ($pdo->query("SHOW COLUMNS FROM liderancas") as $c) $colunasLider[] = $c['Field'];
$temExpectativaLider = in_array('expectativa_votos', $colunasLider, true);

// ---------- tabelas opcionais ----------
$temLiderSecao = false;
$temCoordSecao = false;
try { $pdo->query("SELECT 1 FROM lider_secao LIMIT 1");     $temLiderSecao = true; } catch (Exception $e) {}
try { $pdo->query("SELECT 1 FROM coordenador_secao LIMIT 1"); $temCoordSecao = true; } catch (Exception $e) {}

// ---------- tabela de equipes das lideranças ----------
$temTabelaEquipes = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_equipes'")->fetchColumn();
$colsEquipes      = [];
if ($temTabelaEquipes) {
    foreach ($pdo->query("SHOW COLUMNS FROM lideranca_equipes") as $c) {
        $colsEquipes[] = $c['Field'];
    }
}

// ---------- tabela de seções das equipes (opcional) ----------
$tabEquipeSecao = null;
foreach (['lideranca_equipe_secao', 'equipe_secao'] as $candTab) {
    if ($pdo->query("SHOW TABLES LIKE '$candTab'")->fetchColumn()) {
        $tabEquipeSecao = $candTab;
        break;
    }
}
$temTabMembroSecao = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_membro_secao'")->fetchColumn();

// ---------- tabela de membros dos grupos/equipes das lideranças ----------
$temTabelaMembros  = false;
$colsMembros       = [];
$colLiderFkMembro  = null;
$temColEquipe      = false;
try {
    foreach ($pdo->query("SHOW COLUMNS FROM lideranca_membros") as $c) {
        $colsMembros[] = $c['Field'];
    }
    if ($colsMembros) {
        $temTabelaMembros = true;
        foreach (['lider_id', 'lideranca_id'] as $fkCand) {
            if (in_array($fkCand, $colsMembros, true)) {
                $colLiderFkMembro = $fkCand;
                break;
            }
        }
        $temColEquipe = ($temTabelaEquipes && in_array('equipe_id', $colsMembros, true));
    }
} catch (Exception $e) {
    $temTabelaMembros = false;
}

// ============================================================
// HELPERS
// ============================================================
function classificarSituacao(int $esperado, int $urnas): array {
    if ($esperado <= 0) return ['rotulo' => 'Sem meta', 'classe' => 'sit-sem', 'icone' => '—'];
    if ($urnas >= $esperado) {
        return $urnas > $esperado
            ? ['rotulo' => 'Acima',   'classe' => 'sit-acima',  'icone' => '▲']
            : ['rotulo' => 'Na meta', 'classe' => 'sit-meta',   'icone' => '✔'];
    }
    $pct = ($urnas / $esperado) * 100;
    return $pct >= 70
        ? ['rotulo' => 'Quase',  'classe' => 'sit-quase',  'icone' => '≈']
        : ['rotulo' => 'Abaixo', 'classe' => 'sit-abaixo', 'icone' => '▼'];
}
function fmtPct(?float $p): string {
    return $p === null ? '—' : number_format($p, 1, ',', '.') . '%';
}
function fmtNum(int|float|null $n): string {
    return $n === null ? '—' : number_format((float)$n, 0, ',', '.');
}

// ============================================================
// FILTROS
// ============================================================
$filtroAno    = (int)($_GET['ano']    ?? 0);
$filtroCand   = (int)($_GET['cand']   ?? 0);
$filtroCoord  = (int)($_GET['coord']  ?? 0);
$filtroLider  = (int)($_GET['lider']  ?? 0);
$filtroStatus = $_GET['status'] ?? 'todas';
if (!in_array($filtroStatus, ['todas','ativas','inativas'], true)) $filtroStatus = 'todas';

$mostrarLista = ($filtroAno > 0 && $filtroCand > 0);

// lista de anos
$listaAnos = $pdo->query(
    "SELECT DISTINCT ano FROM votos WHERE ano > 0 ORDER BY ano DESC"
)->fetchAll(PDO::FETCH_COLUMN);

// lista de candidatos do ano selecionado
$listaCandidatos = [];
if ($filtroAno > 0) {
    $stmt = $pdo->prepare(
        "SELECT numero,
                MIN(nomeCandidatoResp) AS nome,
                MIN(nomeCargoPerg)     AS cargo
           FROM votos
          WHERE ano = :ano AND numero > 0 AND nomeCandidatoResp <> ''
          GROUP BY numero
          ORDER BY nome"
    );
    $stmt->execute([':ano' => $filtroAno]);
    $listaCandidatos = $stmt->fetchAll();
}

// lista de coordenadores do ano/candidato
$listaCoords = [];
if ($mostrarLista) {
    $sql = "SELECT c.id, c.nome, c.ativo, c.numero_candidato, c.ano_campanha
              FROM coordenadores c
             WHERE 1=1";
    $pars = [];
    if ($temAnoCampanha)     { $sql .= " AND c.ano_campanha = :ano";     $pars[':ano'] = $filtroAno; }
    if ($temNumeroCandCoord) { $sql .= " AND c.numero_candidato = :num"; $pars[':num'] = $filtroCand; }
    $sql .= " ORDER BY c.ativo DESC, c.nome";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($pars);
    $listaCoords = $stmt->fetchAll();
}

// lista de lideranças
$listaLideres = [];
if ($mostrarLista) {
    $sql = "SELECT l.id, l.nome, l.coordenador_id, l.ativo
              FROM liderancas l
              INNER JOIN coordenadores c ON c.id = l.coordenador_id
             WHERE 1=1";
    $pars = [];
    if ($temAnoCampanha)     { $sql .= " AND c.ano_campanha = :ano";     $pars[':ano'] = $filtroAno; }
    if ($temNumeroCandCoord) { $sql .= " AND c.numero_candidato = :num"; $pars[':num'] = $filtroCand; }
    $sql .= " ORDER BY c.nome, l.nome";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($pars);
    $listaLideres = $stmt->fetchAll();
}

// se escolheu uma liderança, força o coordenador dela
if ($filtroLider > 0) {
    foreach ($listaLideres as $ll) {
        if ((int)$ll['id'] === $filtroLider) {
            $filtroCoord = (int)$ll['coordenador_id'];
            break;
        }
    }
}

// ============================================================
// FILTRO PADRONIZADO DE VOTOS DO CANDIDATO
// ============================================================
function filtroCandVotos(string $aliasCoord, string $colVotos, bool $temTipo, bool $temCargo): string {
    return " AND v.numero = {$aliasCoord}.numero_candidato "
         . " AND v.ano    = {$aliasCoord}.ano_campanha ";
}

// ============================================================
// 1) LIDERANÇAS, EQUIPES E MEMBROS
// ============================================================
$liderancas       = [];
$equipesPorLider  = [];
$membrosPorLider  = [];
$totalEquipesAll  = 0;
$totalMembrosAll  = 0;

if ($mostrarLista) {
    $filtroCandVotos = filtroCandVotos('c', $COL_VOTOS, $temTipoVotavel, $temCargoPergunta);

    $subSecoesUrnas = $temLiderSecao
        ? "(SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
              FROM votos v
             WHERE 1=1 $filtroCandVotos
               AND (v.numeroZona, v.numeroSecao) IN (
                    SELECT ls.numeroZona, ls.numeroSecao
                      FROM lider_secao ls
                     WHERE ls.lider_id = l.id
               ))"
        : "0";
    $subQtdSecoes = $temLiderSecao
        ? "(SELECT COUNT(*) FROM lider_secao ls WHERE ls.lider_id = l.id)"
        : "0";

    $where  = [];
    $params = [];
    if ($temAnoCampanha)     { $where[] = "c.ano_campanha = :ano";     $params[':ano'] = $filtroAno; }
    if ($temNumeroCandCoord) { $where[] = "c.numero_candidato = :num"; $params[':num'] = $filtroCand; }
    if ($filtroCoord > 0)    { $where[] = "c.id = :coord";             $params[':coord'] = $filtroCoord; }
    if ($filtroLider > 0)    { $where[] = "l.id = :lider";             $params[':lider'] = $filtroLider; }
    if ($filtroStatus === 'ativas')   $where[] = "l.ativo = 1";
    if ($filtroStatus === 'inativas') $where[] = "l.ativo = 0";
    $whereStr = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $expL = $temExpectativaLider ? "l.expectativa_votos" : "0";

    $sqlLid = "
        SELECT l.id, l.nome, l.ativo,
               $expL AS expectativa_votos,
               c.id   AS coord_id,
               c.nome AS coord_nome,
               c.ativo AS coord_ativo,
               c.numero_candidato, c.ano_campanha,
               $subSecoesUrnas AS votos_urnas,
               $subQtdSecoes   AS qtd_secoes
        FROM liderancas l
        INNER JOIN coordenadores c ON c.id = l.coordenador_id
        $whereStr
        ORDER BY c.nome, l.nome
    ";
    $stmt = $pdo->prepare($sqlLid);
    $stmt->execute($params);
    $liderancas = $stmt->fetchAll();

    if (!empty($liderancas)) {
        $idsLideres   = array_map(fn($item) => (int)$item['id'], $liderancas);
        $placeholders = implode(',', array_fill(0, count($idsLideres), '?'));

        // Carrega as EQUIPES das lideranças exibidas (com qtd de seções e votos nas urnas)
        if ($temTabelaEquipes) {
            $selRespId   = in_array('responsavel_membro_id', $colsEquipes, true) ? 'e.responsavel_membro_id' : 'NULL AS responsavel_membro_id';
            $joinResp    = ($temTabelaMembros && in_array('responsavel_membro_id', $colsEquipes, true))
                ? "LEFT JOIN lideranca_membros resp ON resp.id = e.responsavel_membro_id"
                : "";
            $selRespNome = ($temTabelaMembros && in_array('responsavel_membro_id', $colsEquipes, true))
                ? "resp.nome AS responsavel_nome"
                : "NULL AS responsavel_nome";
            $selDescEq   = in_array('descricao', $colsEquipes, true) ? 'e.descricao' : 'NULL AS descricao';
            $selAtivoEq  = in_array('ativo', $colsEquipes, true) ? 'COALESCE(e.ativo, 1) AS ativo' : '1 AS ativo';

            // Subconsultas de seções e votos nas urnas atribuídos à equipe
            if ($tabEquipeSecao !== null) {
                $subEqSecoes = "
                    (SELECT COUNT(*) FROM `$tabEquipeSecao` es WHERE es.equipe_id = e.id) AS qtd_secoes_equipe,
                    (SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
                       FROM votos v
                      WHERE 1=1 $filtroCandVotos
                        AND EXISTS (
                            SELECT 1 FROM `$tabEquipeSecao` es
                             WHERE es.equipe_id = e.id
                               AND es.numeroZona = v.numeroZona
                               AND es.numeroSecao = v.numeroSecao
                        )) AS votos_urnas_equipe
                ";
            } elseif ($temTabMembroSecao && $temColEquipe) {
                $subEqSecoes = "
                    (SELECT COUNT(DISTINCT CONCAT(lms.numeroZona, '_', lms.numeroSecao))
                       FROM lideranca_membro_secao lms
                       JOIN lideranca_membros m2 ON m2.id = lms.membro_id
                      WHERE m2.equipe_id = e.id) AS qtd_secoes_equipe,
                    (SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
                       FROM votos v
                      WHERE 1=1 $filtroCandVotos
                        AND EXISTS (
                            SELECT 1 FROM lideranca_membro_secao lms
                            JOIN lideranca_membros m2 ON m2.id = lms.membro_id
                             WHERE m2.equipe_id = e.id
                               AND lms.numeroZona = v.numeroZona
                               AND lms.numeroSecao = v.numeroSecao
                        )) AS votos_urnas_equipe
                ";
            } else {
                $subEqSecoes = "
                    0 AS qtd_secoes_equipe,
                    0 AS votos_urnas_equipe
                ";
            }

            $sqlEq = "
                SELECT e.id, e.lider_id, e.nome, $selDescEq, $selAtivoEq, $selRespId, $selRespNome,
                       $subEqSecoes
                  FROM lideranca_equipes e
                  INNER JOIN liderancas l ON l.id = e.lider_id
                  INNER JOIN coordenadores c ON c.id = l.coordenador_id
                  $joinResp
                 WHERE e.lider_id IN ($placeholders)
                 ORDER BY e.nome ASC
            ";
            $stmtEq = $pdo->prepare($sqlEq);
            $stmtEq->execute($idsLideres);
            foreach ($stmtEq->fetchAll() as $eqRow) {
                $equipesPorLider[(int)$eqRow['lider_id']][] = $eqRow;
                $totalEquipesAll++;
            }
        }

        // Carrega os MEMBROS vinculados às lideranças exibidas
        if ($temTabelaMembros && $colLiderFkMembro !== null) {
            $selNome   = in_array('nome', $colsMembros, true) ? 'nome' : "CONCAT('Membro #', id) AS nome";
            $selApel   = in_array('apelido', $colsMembros, true) ? 'apelido' : "NULL AS apelido";
            $selTel    = in_array('telefone', $colsMembros, true) ? 'telefone'
                       : (in_array('celular', $colsMembros, true) ? 'celular AS telefone' : "NULL AS telefone");
            $selBairro = in_array('bairro', $colsMembros, true) ? 'bairro'
                       : (in_array('comunidade_bairro', $colsMembros, true) ? 'comunidade_bairro AS bairro' : "NULL AS bairro");
            $selFuncao = in_array('funcao', $colsMembros, true) ? 'funcao'
                       : (in_array('papel', $colsMembros, true) ? 'papel AS funcao' : "NULL AS funcao");
            $selExpM   = in_array('expectativa_votos', $colsMembros, true) ? 'COALESCE(expectativa_votos, 0) AS expectativa_votos' : "0 AS expectativa_votos";
            $selAtivoM = in_array('ativo', $colsMembros, true) ? 'COALESCE(ativo, 1) AS ativo' : "1 AS ativo";
            $selEqId   = $temColEquipe ? 'equipe_id' : 'NULL AS equipe_id';

            $orderMembro = in_array('ativo', $colsMembros, true) ? "ativo DESC, nome ASC" : "nome ASC";

            $sqlMembros = "
                SELECT id,
                       `$colLiderFkMembro` AS lider_fk,
                       $selEqId,
                       $selNome,
                       $selApel,
                       $selTel,
                       $selBairro,
                       $selFuncao,
                       $selExpM,
                       $selAtivoM
                  FROM lideranca_membros
                 WHERE `$colLiderFkMembro` IN ($placeholders)
                 ORDER BY $orderMembro
            ";
            $stmtM = $pdo->prepare($sqlMembros);
            $stmtM->execute($idsLideres);

            foreach ($stmtM->fetchAll() as $mRow) {
                $lidFk = (int)$mRow['lider_fk'];
                $membrosPorLider[$lidFk][] = $mRow;
                $totalMembrosAll++;
            }
        }
    }
}

foreach ($liderancas as &$l) {
    $lidId = (int)$l['id'];
    $esp   = (int)($l['expectativa_votos'] ?? 0);
    $urn   = (int)($l['votos_urnas'] ?? 0);
    $l['esperado']          = $esp;
    $l['urnas']             = $urn;
    $l['diferenca']         = $urn - $esp;
    $l['pct']               = $esp > 0 ? round(($urn / $esp) * 100, 1) : null;
    $l['situacao']          = classificarSituacao($esp, $urn);
    $l['equipes']           = $equipesPorLider[$lidId] ?? [];
    $l['qtd_equipes']       = count($l['equipes']);
    $l['membros']           = $membrosPorLider[$lidId] ?? [];
    $l['qtd_membros']       = count($l['membros']);
    $l['soma_meta_membros'] = array_sum(array_map(fn($m) => (int)($m['expectativa_votos'] ?? 0), $l['membros']));
}
unset($l);

// ============================================================
// 2) COORDENADORES
// ============================================================
$coordenadores = [];
if ($mostrarLista) {
    $filtroCandVotos = filtroCandVotos('c', $COL_VOTOS, $temTipoVotavel, $temCargoPergunta);
    $cExpectExpr = $temExpectativaCoord ? "c.expectativa_votos" : "0";

    if ($temCoordSecao) {
        $subCoordUrnas = "(SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
                             FROM votos v
                            WHERE 1=1 $filtroCandVotos
                              AND (v.numeroZona, v.numeroSecao) IN (
                                   SELECT cs.numeroZona, cs.numeroSecao
                                     FROM coordenador_secao cs
                                    WHERE cs.coordenador_id = c.id
                              ))";
        $subCoordZonas = "(SELECT COUNT(DISTINCT cs.numeroZona)
                             FROM coordenador_secao cs
                            WHERE cs.coordenador_id = c.id)";
        $subCoordSecoes = "(SELECT COUNT(*) FROM coordenador_secao cs
                            WHERE cs.coordenador_id = c.id)";
    } else {
        $subCoordUrnas = $temLiderSecao
            ? "(SELECT COALESCE(SUM(v.`$COL_VOTOS`), 0)
                  FROM votos v
                 WHERE 1=1 $filtroCandVotos
                   AND (v.numeroZona, v.numeroSecao) IN (
                        SELECT DISTINCT ls.numeroZona, ls.numeroSecao
                          FROM lider_secao ls
                          INNER JOIN liderancas l2 ON l2.id = ls.lider_id
                         WHERE l2.coordenador_id = c.id AND l2.ativo = 1
                   ))"
            : "0";
        $subCoordZonas  = "0";
        $subCoordSecoes = "0";
    }

    $where  = [];
    $params = [];
    if ($temAnoCampanha)     { $where[] = "c.ano_campanha = :ano";     $params[':ano'] = $filtroAno; }
    if ($temNumeroCandCoord) { $where[] = "c.numero_candidato = :num"; $params[':num'] = $filtroCand; }
    if ($filtroCoord > 0)    { $where[] = "c.id = :coord";             $params[':coord'] = $filtroCoord; }
    $whereStr = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

    $sqlCoord = "
        SELECT c.id, c.nome, c.ativo, c.numero_candidato, c.ano_campanha,
               $cExpectExpr     AS esperado,
               $subCoordUrnas   AS urnas,
               $subCoordZonas   AS qtd_zonas,
               $subCoordSecoes  AS qtd_secoes,
               (SELECT COUNT(*) FROM liderancas l WHERE l.coordenador_id = c.id) AS qtd_lid,
               (SELECT COUNT(*) FROM liderancas l WHERE l.coordenador_id = c.id AND l.ativo = 1) AS qtd_lid_ativ,
               (SELECT MIN(nomeCandidatoResp) FROM votos v
                 WHERE v.numero = c.numero_candidato AND v.ano = c.ano_campanha) AS candidato,
               (SELECT MIN(nomeCargoPerg) FROM votos v
                 WHERE v.numero = c.numero_candidato AND v.ano = c.ano_campanha) AS candidato_cargo
        FROM coordenadores c
        $whereStr
        ORDER BY c.nome
    ";
    $stmt = $pdo->prepare($sqlCoord);
    $stmt->execute($params);
    $coordenadores = $stmt->fetchAll();
}

foreach ($coordenadores as &$c) {
    $esp = (int)$c['esperado'];
    $urn = (int)$c['urnas'];
    $c['diferenca'] = $urn - $esp;
    $c['pct']       = $esp > 0 ? round(($urn / $esp) * 100, 1) : null;
    $c['situacao']  = classificarSituacao($esp, $urn);

    $c['qtd_acima'] = 0; $c['qtd_meta'] = 0;
    $c['qtd_quase'] = 0; $c['qtd_abaixo'] = 0; $c['qtd_sem'] = 0;
    foreach ($liderancas as $l) {
        if ((int)$l['coord_id'] !== (int)$c['id']) continue;
        switch ($l['situacao']['classe']) {
            case 'sit-acima':  $c['qtd_acima']++;  break;
            case 'sit-meta':   $c['qtd_meta']++;   break;
            case 'sit-quase':  $c['qtd_quase']++;  break;
            case 'sit-abaixo': $c['qtd_abaixo']++; break;
            default:           $c['qtd_sem']++;    break;
        }
    }
}
unset($c);

// ============================================================
// 3) TOTAIS
// ============================================================
$tot = [
    'coords' => count($coordenadores), 'coords_ativos' => 0,
    'liderancas' => count($liderancas), 'liderancas_ativas' => 0,
    'equipes' => $totalEquipesAll,
    'membros' => $totalMembrosAll,
    'esperado' => 0, 'urnas' => 0,
    'acima' => 0, 'meta' => 0, 'quase' => 0, 'abaixo' => 0, 'sem' => 0,
];
foreach ($coordenadores as $c) if ((int)$c['ativo'] === 1) $tot['coords_ativos']++;

foreach ($liderancas as $l) {
    if ((int)$l['ativo'] === 1) {
        $tot['liderancas_ativas']++;
        $tot['esperado'] += (int)$l['esperado'];
        $tot['urnas']    += (int)$l['urnas'];
    }
    switch ($l['situacao']['classe']) {
        case 'sit-acima':  $tot['acima']++;  break;
        case 'sit-meta':   $tot['meta']++;   break;
        case 'sit-quase':  $tot['quase']++;  break;
        case 'sit-abaixo': $tot['abaixo']++; break;
        default:           $tot['sem']++;    break;
    }
}
$tot['diferenca'] = $tot['urnas'] - $tot['esperado'];
$tot['pct'] = $tot['esperado'] > 0 ? round(($tot['urnas'] / $tot['esperado']) * 100, 1) : null;

// ============================================================
// RÓTULOS DOS FILTROS
// ============================================================
$nomeCandFiltro = '';
if ($filtroCand > 0) {
    foreach ($listaCandidatos as $cc) {
        if ((int)$cc['numero'] === $filtroCand) { $nomeCandFiltro = $cc['nome']; break; }
    }
}
$nomeCoordFiltro = '';
if ($filtroCoord > 0) {
    foreach ($listaCoords as $cc) {
        if ((int)$cc['id'] === $filtroCoord) { $nomeCoordFiltro = $cc['nome']; break; }
    }
}
$nomeLiderFiltro = '';
if ($filtroLider > 0) {
    foreach ($listaLideres as $ll) {
        if ((int)$ll['id'] === $filtroLider) { $nomeLiderFiltro = $ll['nome']; break; }
    }
}
$temFiltro = ($filtroAno > 0 || $filtroCand > 0 || $filtroCoord > 0 || $filtroLider > 0 || $filtroStatus !== 'todas');
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>Relatório de Desempenho</title>
<style>
    body { font-family: Arial, sans-serif; margin: 20px; background:#f7f7f7; color:#333; }
    h1 { color:#333; margin-bottom:4px; }
    h2.sec { font-size:16px; color:#6f42c1; margin:26px 0 10px; }
    .info-col { font-size:11px; color:#666; margin-bottom:16px; }
    .info-col code { background:#f4f4f4; padding:1px 5px; border-radius:3px; }
    .info-col .aviso { color:#856404; background:#fff3cd;
        padding:2px 8px; border-radius:6px; font-weight:bold; margin-left:6px; }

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
    .filtros .campo { display:flex; flex-direction:column; min-width:200px; flex:1; }
    .filtros .campo label {
        font-size:11px; font-weight:bold; color:#555;
        text-transform:uppercase; letter-spacing:.5px; margin-bottom:4px;
    }
    .filtros .campo select {
        padding:8px 10px; border:1px solid #ccc; border-radius:4px;
        font-size:13px; background:#fff; font-family:inherit; width:100%;
        cursor:pointer;
    }
    .filtros .campo select:focus {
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

    .badge-filtro {
        background:#e6f0fa; color:#0069d9; padding:4px 12px;
        border-radius:12px; font-size:12px; font-weight:bold;
        display:inline-flex; align-items:center; gap:6px;
        margin-right:6px; margin-bottom:6px;
    }
    .badge-filtro .x {
        cursor:pointer; color:#0069d9; text-decoration:none;
        font-size:14px; line-height:1; font-weight:bold;
    }
    .badge-filtro .x:hover { color:#dc3545; }

    .kpis { display:flex; gap:15px; flex-wrap:wrap; margin-bottom:15px; }
    .kpi {
        background:#fff; border-radius:8px; padding:14px 22px;
        box-shadow:0 1px 3px rgba(0,0,0,.1); min-width:165px;
        border-left:5px solid #6f42c1;
    }
    .kpi .rotulo { font-size:11px; text-transform:uppercase; color:#666; letter-spacing:1px; }
    .kpi .valor  { font-size:26px; font-weight:bold; color:#6f42c1; margin-top:4px; }
    .kpi .mini   { font-size:11px; color:#999; margin-top:2px; }
    .kpi.verde   { border-left-color:#28a745; } .kpi.verde .valor { color:#28a745; }
    .kpi.azul    { border-left-color:#0069d9; } .kpi.azul .valor  { color:#0069d9; }
    .kpi.roxo    { border-left-color:#6f42c1; } .kpi.roxo .valor  { color:#6f42c1; }
    .kpi.laranja { border-left-color:#fd7e14; } .kpi.laranja .valor { color:#fd7e14; }
    .kpi.teal    { border-left-color:#17a2b8; } .kpi.teal .valor  { color:#17a2b8; }
    .kpi.vermelho{ border-left-color:#dc3545; } .kpi.vermelho .valor { color:#dc3545; }

    table { border-collapse:collapse; width:100%; background:#fff; margin-bottom:15px; }
    th, td { border:1px solid #ddd; padding:8px 10px; text-align:left; vertical-align:middle; font-size:13px; }
    th { background:#6f42c1; color:#fff; }
    tr:nth-child(even) { background:#f9f9f9; }
    tr:hover { background:#f6f0ff; }
    tr.linha-total { background:#f6f0ff; font-weight:bold; }
    tr.linha-total td { border-top:2px solid #6f42c1; }
    .num { text-align:right; } .centro { text-align:center; }

    .badge { display:inline-block; padding:2px 8px; border-radius:12px;
             font-size:11px; font-weight:bold; margin:1px 2px; white-space:nowrap; }
    .badge-coord { background:#e6f0fa; color:#0069d9; }
    .badge-cand  { background:#e7d9ff; color:#4a1d96; font-weight:bold; }
    .badge-ano   { background:#ede7f6; color:#4527a0; }
    .badge-ativo { background:#d4f5dd; color:#1c7a34; }
    .badge-inativo{ background:#f0f0f0; color:#888; }
    .badge-votos { background:#fff0e0; color:#c25b00; }
    .badge-urnas { background:#d9edf7; color:#0c5460; }
    .badge-sec   { background:#fff8e1; color:#8a6d00; }
    .badge-pos   { background:#d4f5dd; color:#1c7a34; }
    .badge-neg   { background:#fdecea; color:#a71d2a; }
    .badge-zero  { background:#f0f0f0; color:#666; }
    .badge-pct-ok  { background:#d4f5dd; color:#1c7a34; }
    .badge-pct-med { background:#fff3cd; color:#856404; }
    .badge-pct-ruim{ background:#fdecea; color:#a71d2a; }
    .vazio { color:#999; font-style:italic; font-size:12px; }

    .sit { display:inline-block; padding:3px 10px; border-radius:12px;
           font-size:11px; font-weight:bold; white-space:nowrap; }
    .sit-acima  { background:#d4f5dd; color:#0e5c22; border:1px solid #87c99a; }
    .sit-meta   { background:#28a745; color:#fff; }
    .sit-quase  { background:#fff3cd; color:#856404; border:1px solid #f0d175; }
    .sit-abaixo { background:#fdecea; color:#a71d2a; border:1px solid #e4a4ab; }
    .sit-sem    { background:#f0f0f0; color:#888; }
    .sit .ico   { font-size:12px; margin-right:3px; }

    /* Controles de Exibir/Ocultar Equipes e Membros */
    .barra-sec-lideres {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
        margin: 26px 0 10px;
    }
    .barra-sec-lideres h2.sec { margin: 0; }
    .btn-toggle-todos {
        background: #6f42c1;
        color: #fff;
        border: none;
        border-radius: 5px;
        padding: 6px 13px;
        font-size: 12.5px;
        font-weight: bold;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .btn-toggle-todos:hover { background: #59339d; }

    .btn-toggle-grupo {
        background: #f3e8ff;
        color: #5b21b6;
        border: 1px solid #d8b4fe;
        border-radius: 12px;
        padding: 3px 10px;
        font-size: 11.5px;
        font-weight: bold;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        transition: all .15s;
        white-space: nowrap;
    }
    .btn-toggle-grupo:hover { background: #e9d5ff; }
    .btn-toggle-grupo.aberto {
        background: #6f42c1;
        color: #fff;
        border-color: #6f42c1;
    }

    tr.linha-membros-grupo {
        display: none;
        background: #faf5ff !important;
    }
    tr.linha-membros-grupo.visivel { display: table-row; }
    tr.linha-membros-grupo > td {
        padding: 12px 16px 14px 28px;
        border-top: none;
        border-bottom: 2px solid #d8b4fe;
    }
    .caixa-grupo {
        background: #fff;
        border: 1px solid #e9d5ff;
        border-left: 4px solid #6f42c1;
        border-radius: 6px;
        padding: 12px 14px;
    }
    .caixa-grupo-titulo {
        font-size: 12.5px;
        font-weight: bold;
        color: #5b21b6;
        margin-bottom: 10px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }
    .bloco-equipe {
        border: 1px solid #ddd6fe;
        border-radius: 6px;
        margin-bottom: 10px;
        overflow: hidden;
    }
    .bloco-equipe:last-child { margin-bottom: 0; }
    .bloco-equipe-cab {
        background: #f3e8ff;
        padding: 7px 12px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        font-size: 12px;
        color: #4c1d95;
        border-bottom: 1px solid #ddd6fe;
    }
    .bloco-equipe.sem-eq { border-color: #dee2e6; }
    .bloco-equipe.sem-eq .bloco-equipe-cab {
        background: #f1f3f5;
        color: #495057;
        border-bottom-color: #dee2e6;
    }
    table.tabela-membros {
        width: 100%;
        margin-bottom: 0;
        border-collapse: collapse;
    }
    table.tabela-membros th {
        background: #ede9fe;
        color: #4c1d95;
        font-size: 11.5px;
        padding: 6px 8px;
        border: 1px solid #ddd6fe;
    }
    .bloco-equipe.sem-eq table.tabela-membros th {
        background: #e9ecef;
        color: #495057;
        border-color: #dee2e6;
    }
    table.tabela-membros td {
        font-size: 12.5px;
        padding: 6px 8px;
        border: 1px solid #ede9fe;
        background: #fff;
    }
    table.tabela-membros tr:nth-child(even) td { background: #fcfaff; }

    .link-voltar { display:inline-block; margin-bottom:15px; color:#0069d9; text-decoration:none; }
    .link-voltar:hover { text-decoration:underline; }
    .aviso { background:#fff3cd; border-left:5px solid #ffc107;
             padding:12px 16px; border-radius:6px; margin-bottom:20px; }

    .btn-imprimir { background:#0069d9; color:#fff; padding:8px 14px;
                    border-radius:4px; border:none; cursor:pointer;
                    font-size:14px; margin-right:8px; }
    .btn-imprimir:hover { background:#0053b3; }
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

<h1>Relatório de Desempenho</h1>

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
        <span class="badge-admin">🔓 admin (não autorizado a excluir)</span>
    <?php else: ?>
        <span class="badge-visitante">👁️ visitante</span>
    <?php endif; ?>
</div>

<div style="display:flex; justify-content:space-between; align-items:flex-start;">
    <div>
        <p class="info-col" style="margin-top:0;">
            Coluna de votos: <strong><?= htmlspecialchars($COL_VOTOS) ?></strong> ·
            Expectativa em <code>coordenadores</code>/<code>liderancas</code>:
            <?php if ($temExpectativaCoord || $temExpectativaLider): ?><strong>ok</strong>
            <?php else: ?><span class="aviso">não existe — usando 0</span><?php endif; ?>
            ·
            <code>coordenador_secao</code>:
            <?php if ($temCoordSecao): ?><strong>existe</strong>
            <?php else: ?><span class="aviso">não existe</span><?php endif; ?>
            ·
            <code>lider_secao</code>:
            <?php if ($temLiderSecao): ?><strong>existe</strong>
            <?php else: ?><span class="aviso">não existe</span><?php endif; ?>
            ·
            <code>lideranca_equipes</code>:
            <?php if ($temTabelaEquipes): ?><strong>existe</strong>
            <?php else: ?><span class="aviso">não existe</span><?php endif; ?>
            · Gerado em <?= date('d/m/Y H:i') ?>
        </p>
    </div>
    <button class="btn-imprimir no-print" onclick="window.print()">🖨 Imprimir</button>
</div>

<!-- ============================================================
     PAINEL DE FILTROS
     ============================================================ -->
<form class="filtros no-print" method="get" action="relatorio_desempenho.php" id="form-filtros">

    <div class="campo">
        <label for="f-ano">Ano da campanha *</label>
        <select name="ano" id="f-ano" required>
            <option value="0">— Selecione —</option>
            <?php foreach ($listaAnos as $a): ?>
                <option value="<?= (int)$a ?>" <?= ((int)$a === $filtroAno) ? 'selected' : '' ?>>
                    <?= (int)$a ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="campo">
        <label for="f-cand">Candidato *</label>
        <select name="cand" id="f-cand">
            <option value="0">— Selecione o ano primeiro —</option>
            <?php foreach ($listaCandidatos as $c): ?>
                <option value="<?= (int)$c['numero'] ?>"
                    <?= ((int)$c['numero'] === $filtroCand) ? 'selected' : '' ?>>
                    Nº <?= (int)$c['numero'] ?> — <?= htmlspecialchars($c['nome']) ?>
                    <?= $c['cargo'] ? ' (' . htmlspecialchars($c['cargo']) . ')' : '' ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <?php if ($mostrarLista): ?>
    <div class="campo">
        <label for="f-coord">Coordenador</label>
        <select name="coord" id="f-coord">
            <option value="0">— Todos os coordenadores —</option>
            <?php foreach ($listaCoords as $cc): ?>
                <option value="<?= (int)$cc['id'] ?>"
                    <?= $filtroCoord === (int)$cc['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($cc['nome']) ?>
                    <?= (int)$cc['ativo'] === 0 ? ' (inativo)' : '' ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="campo">
        <label for="f-lider">Liderança</label>
        <select name="lider" id="f-lider">
            <option value="0">— Todas as lideranças —</option>
            <?php foreach ($listaLideres as $ll): ?>
                <option value="<?= (int)$ll['id'] ?>"
                        data-coord="<?= (int)$ll['coordenador_id'] ?>"
                    <?= $filtroLider === (int)$ll['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($ll['nome']) ?>
                    <?= (int)$ll['ativo'] === 0 ? ' (inativa)' : '' ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="campo" style="max-width:180px;">
        <label for="f-status">Status</label>
        <select name="status" id="f-status">
            <option value="todas"    <?= $filtroStatus === 'todas'    ? 'selected' : '' ?>>Todas</option>
            <option value="ativas"   <?= $filtroStatus === 'ativas'   ? 'selected' : '' ?>>Só ativas</option>
            <option value="inativas" <?= $filtroStatus === 'inativas' ? 'selected' : '' ?>>Só inativas</option>
        </select>
    </div>
    <?php endif; ?>

    <div class="acoes">
        <button type="submit" class="btn-filtrar">🔍 Filtrar</button>
        <a href="relatorio_desempenho.php" class="btn-limpar">Limpar</a>
    </div>
</form>

<!-- Badges dos filtros ativos -->
<?php if ($temFiltro): ?>
<div class="no-print" style="margin-bottom:16px;">
    <span style="font-size:12px; color:#666; margin-right:8px;">Filtros ativos:</span>

    <?php if ($filtroAno > 0): ?>
        <span class="badge-filtro">
            📅 <?= (int)$filtroAno ?>
            <a class="x" href="?<?= http_build_query(['ano' => 0, 'cand' => 0, 'coord' => 0, 'lider' => 0, 'status' => 'todas']) ?>">×</a>
        </span>
    <?php endif; ?>

    <?php if ($filtroCand > 0): ?>
        <span class="badge-filtro">
            🗳 Nº <?= (int)$filtroCand ?> — <?= htmlspecialchars($nomeCandFiltro) ?>
            <a class="x" href="?<?= http_build_query(['ano' => $filtroAno, 'cand' => 0, 'coord' => 0, 'lider' => 0, 'status' => $filtroStatus]) ?>">×</a>
        </span>
    <?php endif; ?>

    <?php if ($filtroCoord > 0): ?>
        <span class="badge-filtro">
            👔 <?= htmlspecialchars($nomeCoordFiltro) ?>
            <a class="x" href="?<?= http_build_query(['ano' => $filtroAno, 'cand' => $filtroCand, 'coord' => 0, 'lider' => 0, 'status' => $filtroStatus]) ?>">×</a>
        </span>
    <?php endif; ?>

    <?php if ($filtroLider > 0): ?>
        <span class="badge-filtro">
            👤 <?= htmlspecialchars($nomeLiderFiltro) ?>
            <a class="x" href="?<?= http_build_query(['ano' => $filtroAno, 'cand' => $filtroCand, 'coord' => $filtroCoord, 'lider' => 0, 'status' => $filtroStatus]) ?>">×</a>
        </span>
    <?php endif; ?>

    <?php if ($filtroStatus !== 'todas'): ?>
        <span class="badge-filtro">
            <?= $filtroStatus === 'ativas' ? '🟢 Só ativas' : '⚪ Só inativas' ?>
            <a class="x" href="?<?= http_build_query(['ano' => $filtroAno, 'cand' => $filtroCand, 'coord' => $filtroCoord, 'lider' => $filtroLider, 'status' => 'todas']) ?>">×</a>
        </span>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!$mostrarLista): ?>
    <div class="aviso">
        ⚠️ Selecione o <strong>ano da campanha</strong> e o <strong>candidato</strong>
        para visualizar o relatório.
    </div>
<?php else: ?>

<!-- ============================================================
     KPIs GERAIS
     ============================================================ -->
<div class="kpis">
    <div class="kpi azul">
        <div class="rotulo">Coordenadores</div>
        <div class="valor"><?= fmtNum($tot['coords']) ?></div>
        <div class="mini"><?= fmtNum($tot['coords_ativos']) ?> ativos</div>
    </div>
    <div class="kpi">
        <div class="rotulo">Lideranças</div>
        <div class="valor"><?= fmtNum($tot['liderancas']) ?></div>
        <div class="mini"><?= fmtNum($tot['liderancas_ativas']) ?> ativas</div>
    </div>
    <?php if ($temTabelaEquipes || $temTabelaMembros): ?>
    <div class="kpi roxo">
        <div class="rotulo">Equipes &amp; Membros</div>
        <div class="valor"><?= fmtNum($tot['equipes']) ?> <span style="font-size:15px;font-weight:normal;color:#666;">eq.</span></div>
        <div class="mini"><?= fmtNum($tot['membros']) ?> membro(s) vinculado(s)</div>
    </div>
    <?php endif; ?>
    <div class="kpi laranja">
        <div class="rotulo">Votos esperados</div>
        <div class="valor"><?= fmtNum($tot['esperado']) ?></div>
        <div class="mini">soma das lideranças ativas</div>
    </div>
    <div class="kpi teal">
        <div class="rotulo">Votos das urnas</div>
        <div class="valor"><?= fmtNum($tot['urnas']) ?></div>
    </div>
    <div class="kpi <?= $tot['diferenca'] >= 0 ? 'verde' : 'vermelho' ?>">
        <div class="rotulo">Diferença</div>
        <div class="valor"><?= ($tot['diferenca'] > 0 ? '+' : '') . fmtNum($tot['diferenca']) ?></div>
        <div class="mini"><?= fmtPct($tot['pct']) ?> do esperado</div>
    </div>
</div>

<!-- ============================================================
     ANÁLISE DETALHADA POR COORDENADOR
     ============================================================ -->
<h2 class="sec">📋 Análise detalhada por coordenador</h2>

<table>
    <thead>
        <tr>
            <th>Candidato</th>
            <th>Coordenador</th>
            <th class="centro" style="width:60px;">Status</th>
            <th class="centro" style="width:70px;">Seções</th>
            <th class="centro" style="width:70px;">Líderes</th>
            <th class="num" style="width:100px;">Esperado</th>
            <th class="num" style="width:100px;">Urnas</th>
            <th class="num" style="width:90px;">Diferença</th>
            <th class="centro" style="width:80px;">%</th>
            <th class="centro" style="width:70px;">▲ Acima</th>
            <th class="centro" style="width:70px;">✔ Meta</th>
            <th class="centro" style="width:70px;">≈ Quase</th>
            <th class="centro" style="width:70px;">▼ Abaixo</th>
            <th class="centro" style="width:70px;">— Sem</th>
        </tr>
    </thead>
    <tbody>
        <?php if (!$coordenadores): ?>
            <tr><td colspan="14" class="centro vazio" style="padding:20px;">
                Nenhum coordenador para os filtros selecionados.
            </td></tr>
        <?php else: ?>
            <?php foreach ($coordenadores as $c): ?>
                <?php $dif = (int)$c['diferenca']; ?>
                <tr>
                    <td>
                        <span class="badge badge-ano"><?= (int)$c['ano_campanha'] ?></span>
                        <span class="badge badge-cand">Nº <?= (int)$c['numero_candidato'] ?></span>
                        <?php if (!empty($c['candidato'])): ?>
                            <div style="font-size:11px;color:#666;margin-top:3px;">
                                <?= htmlspecialchars($c['candidato']) ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td><strong><?= htmlspecialchars($c['nome']) ?></strong></td>
                    <td class="centro">
                        <?= (int)$c['ativo'] === 1
                            ? '<span class="badge badge-ativo">Ativo</span>'
                            : '<span class="badge badge-inativo">Inativo</span>' ?>
                    </td>
                    <td class="centro"><?= fmtNum($c['qtd_secoes']) ?></td>
                    <td class="centro"><?= fmtNum($c['qtd_lid_ativ']) ?></td>
                    <td class="num"><span class="badge badge-votos"><?= fmtNum($c['esperado']) ?></span></td>
                    <td class="num"><span class="badge badge-urnas"><?= fmtNum($c['urnas']) ?></span></td>
                    <td class="num">
                        <span class="badge <?= $dif > 0 ? 'badge-pos' : ($dif < 0 ? 'badge-neg' : 'badge-zero') ?>">
                            <?= ($dif > 0 ? '+' : '') . fmtNum($dif) ?>
                        </span>
                    </td>
                    <td class="centro">
                        <?php if ($c['pct'] !== null): ?>
                            <span class="badge <?= $c['pct'] >= 100 ? 'badge-pct-ok' : ($c['pct'] >= 70 ? 'badge-pct-med' : 'badge-pct-ruim') ?>">
                                <?= fmtPct($c['pct']) ?>
                            </span>
                        <?php else: ?><span class="vazio">—</span><?php endif; ?>
                    </td>
                    <td class="centro"><?= (int)$c['qtd_acima']  ?: '<span class="vazio">0</span>' ?></td>
                    <td class="centro"><?= (int)$c['qtd_meta']   ?: '<span class="vazio">0</span>' ?></td>
                    <td class="centro"><?= (int)$c['qtd_quase']  ?: '<span class="vazio">0</span>' ?></td>
                    <td class="centro"><?= (int)$c['qtd_abaixo'] ?: '<span class="vazio">0</span>' ?></td>
                    <td class="centro"><?= (int)$c['qtd_sem']    ?: '<span class="vazio">0</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="linha-total">
                <td colspan="5" style="text-align:right;">Total geral</td>
                <td class="num"><?= fmtNum($tot['esperado']) ?></td>
                <td class="num"><?= fmtNum($tot['urnas']) ?></td>
                <td class="num"><?= ($tot['diferenca'] > 0 ? '+' : '') . fmtNum($tot['diferenca']) ?></td>
                <td class="centro"><?= fmtPct($tot['pct']) ?></td>
                <td class="centro"><?= fmtNum($tot['acima']) ?></td>
                <td class="centro"><?= fmtNum($tot['meta']) ?></td>
                <td class="centro"><?= fmtNum($tot['quase']) ?></td>
                <td class="centro"><?= fmtNum($tot['abaixo']) ?></td>
                <td class="centro"><?= fmtNum($tot['sem']) ?></td>
            </tr>
        <?php endif; ?>
    </tbody>
</table>

<!-- ============================================================
     DETALHAMENTO POR LIDERANÇA + EQUIPES E MEMBROS
     ============================================================ -->
<div class="barra-sec-lideres">
    <h2 class="sec">🧩 Detalhamento por liderança, equipes e membros</h2>
    <?php if ($totalEquipesAll > 0 || $totalMembrosAll > 0): ?>
        <button type="button" class="btn-toggle-todos no-print" id="btn-toggle-todos-membros" data-aberto="0">
            👁️ Exibir todas as equipes/membros (<?= fmtNum($totalEquipesAll) ?> eq. · <?= fmtNum($totalMembrosAll) ?> mb.)
        </button>
    <?php endif; ?>
</div>

<table>
    <thead>
        <tr>
            <th>Liderança</th>
            <th>Coordenador</th>
            <th class="centro" style="width:175px;">Equipes / Membros</th>
            <th class="centro" style="width:70px;">Status</th>
            <th class="centro" style="width:75px;">Seções</th>
            <th class="num" style="width:95px;">Esperado</th>
            <th class="num" style="width:95px;">Urnas</th>
            <th class="num" style="width:90px;">Diferença</th>
            <th class="centro" style="width:75px;">%</th>
            <th class="centro" style="width:105px;">Situação</th>
        </tr>
    </thead>
    <tbody>
        <?php if (!$liderancas): ?>
            <tr><td colspan="10" class="centro vazio" style="padding:20px;">
                Nenhuma liderança para os filtros selecionados.
            </td></tr>
        <?php else: ?>
            <?php foreach ($liderancas as $l): ?>
                <?php
                $lidId        = (int)$l['id'];
                $dif          = (int)$l['diferenca'];
                $qtdEquipes   = (int)$l['qtd_equipes'];
                $qtdMembros   = (int)$l['qtd_membros'];
                $equipes      = $l['equipes'];
                $membros      = $l['membros'];
                $temEstrutura = ($qtdEquipes > 0 || $qtdMembros > 0);
                ?>
                <tr>
                    <td><strong><?= htmlspecialchars($l['nome']) ?></strong></td>
                    <td><span class="badge badge-coord"><?= htmlspecialchars($l['coord_nome']) ?></span></td>
                    <td class="centro">
                        <?php if ($temEstrutura): ?>
                            <button type="button"
                                    class="btn-toggle-grupo no-print"
                                    data-target="grupo-lid-<?= $lidId ?>"
                                    data-eq="<?= $qtdEquipes ?>"
                                    data-mb="<?= $qtdMembros ?>"
                                    aria-expanded="false"
                                    title="Exibir ou ocultar equipes e membros">
                                🧩 <?= $qtdEquipes ?> eq. · <?= $qtdMembros ?> mb. ▾
                            </button>
                        <?php else: ?>
                            <span class="vazio">Individual</span>
                        <?php endif; ?>
                    </td>
                    <td class="centro">
                        <?= (int)$l['ativo'] === 1
                            ? '<span class="badge badge-ativo">Ativa</span>'
                            : '<span class="badge badge-inativo">Inativa</span>' ?>
                    </td>
                    <td class="centro"><?= fmtNum($l['qtd_secoes']) ?></td>
                    <td class="num"><span class="badge badge-votos"><?= fmtNum($l['esperado']) ?></span></td>
                    <td class="num"><span class="badge badge-urnas"><?= fmtNum($l['urnas']) ?></span></td>
                    <td class="num">
                        <span class="badge <?= $dif > 0 ? 'badge-pos' : ($dif < 0 ? 'badge-neg' : 'badge-zero') ?>">
                            <?= ($dif > 0 ? '+' : '') . fmtNum($dif) ?>
                        </span>
                    </td>
                    <td class="centro">
                        <?php if ($l['pct'] !== null): ?>
                            <span class="badge <?= $l['pct'] >= 100 ? 'badge-pct-ok' : ($l['pct'] >= 70 ? 'badge-pct-med' : 'badge-pct-ruim') ?>">
                                <?= fmtPct($l['pct']) ?>
                            </span>
                        <?php else: ?><span class="vazio">—</span><?php endif; ?>
                    </td>
                    <td class="centro">
                        <span class="sit <?= $l['situacao']['classe'] ?>">
                            <span class="ico"><?= $l['situacao']['icone'] ?></span><?= $l['situacao']['rotulo'] ?>
                        </span>
                    </td>
                </tr>

                <?php if ($temEstrutura): ?>
                    <tr class="linha-membros-grupo" id="grupo-lid-<?= $lidId ?>">
                        <td colspan="10">
                            <div class="caixa-grupo">
                                <div class="caixa-grupo-titulo">
                                    <span>↳ Equipes e membros de <strong><?= htmlspecialchars($l['nome']) ?></strong> (<?= $qtdEquipes ?> equipe<?= $qtdEquipes != 1 ? 's' : '' ?> · <?= $qtdMembros ?> membro<?= $qtdMembros != 1 ? 's' : '' ?>)</span>
                                    <?php if ((int)$l['soma_meta_membros'] > 0): ?>
                                        <span style="font-weight:normal; color:#555;">
                                            Expectativa somada dos membros: <strong><?= fmtNum((int)$l['soma_meta_membros']) ?></strong> votos
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <?php
                                // 1) Exibe cada equipe e os membros dela com META x URNAS
                                foreach ($equipes as $eq):
                                    $eqId     = (int)$eq['id'];
                                    $mbEq     = array_values(array_filter(
                                        $membros,
                                        fn($m) => (int)($m['equipe_id'] ?? 0) === $eqId
                                    ));
                                    $metaEq   = array_sum(array_map(fn($m) => (int)($m['expectativa_votos'] ?? 0), $mbEq));
                                    $urnasEq  = (int)($eq['votos_urnas_equipe'] ?? 0);
                                    $secoesEq = (int)($eq['qtd_secoes_equipe'] ?? 0);
                                    $difEq    = $urnasEq - $metaEq;
                                    $pctEq    = $metaEq > 0 ? round(($urnasEq / $metaEq) * 100, 1) : null;
                                    $clsDifEq = $difEq > 0 ? 'badge-pos' : ($difEq < 0 ? 'badge-neg' : 'badge-zero');
                                    $clsPctEq = $pctEq === null ? 'badge-zero'
                                        : ($pctEq >= 100 ? 'badge-pct-ok' : ($pctEq >= 70 ? 'badge-pct-med' : 'badge-pct-ruim'));
                                ?>
                                <div class="bloco-equipe">
                                    <div class="bloco-equipe-cab">
                                        <div>
                                            <strong>🧩 <?= htmlspecialchars((string)$eq['nome']) ?></strong>
                                            <?php if ((int)$eq['ativo'] === 0): ?>
                                                <span class="badge badge-inativo">Inativa</span>
                                            <?php endif; ?>
                                            <?php if (!empty($eq['responsavel_nome'])): ?>
                                                &nbsp;·&nbsp; Resp.: <strong>⭐ <?= htmlspecialchars((string)$eq['responsavel_nome']) ?></strong>
                                            <?php endif; ?>
                                        </div>
                                        <div>
                                            <span class="badge badge-cand"><?= count($mbEq) ?> membro<?= count($mbEq) != 1 ? 's' : '' ?></span>
                                            <?php if ($tabEquipeSecao !== null || $temTabMembroSecao): ?>
                                                <span class="badge badge-sec"><?= fmtNum($secoesEq) ?> seç.</span>
                                            <?php endif; ?>
                                            <span class="badge badge-votos">Meta: <?= fmtNum($metaEq) ?></span>
                                            <span class="badge badge-urnas">Urnas: <?= fmtNum($urnasEq) ?></span>
                                            <span class="badge <?= $clsDifEq ?>">Saldo: <?= ($difEq > 0 ? '+' : '') . fmtNum($difEq) ?></span>
                                            <?php if ($pctEq !== null): ?>
                                                <span class="badge <?= $clsPctEq ?>"><?= fmtPct($pctEq) ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <?php if (!$mbEq): ?>
                                        <div style="padding:8px 12px;" class="vazio">Nenhum membro vinculado a esta equipe.</div>
                                    <?php else: ?>
                                        <table class="tabela-membros">
                                            <thead>
                                                <tr>
                                                    <th style="width:45px;" class="centro">#</th>
                                                    <th>Nome do Membro</th>
                                                    <th>Função / Papel</th>
                                                    <th>Bairro</th>
                                                    <th>Telefone</th>
                                                    <th class="num" style="width:120px;">Expectativa Votos</th>
                                                    <th class="centro" style="width:85px;">Status</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($mbEq as $idxM => $m):
                                                    $ehResp = ((int)($eq['responsavel_membro_id'] ?? 0) === (int)$m['id']);
                                                ?>
                                                    <tr>
                                                        <td class="centro"><?= $idxM + 1 ?></td>
                                                        <td>
                                                            <?= $ehResp ? '⭐ ' : '' ?><strong><?= htmlspecialchars((string)$m['nome']) ?></strong>
                                                            <?php if (!empty($m['apelido'])): ?>
                                                                <span style="color:#666; font-size:11.5px;">(<?= htmlspecialchars((string)$m['apelido']) ?>)</span>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td><?= !empty($m['funcao']) ? htmlspecialchars((string)$m['funcao']) : '<span class="vazio">—</span>' ?></td>
                                                        <td><?= !empty($m['bairro']) ? htmlspecialchars((string)$m['bairro']) : '<span class="vazio">—</span>' ?></td>
                                                        <td><?= !empty($m['telefone']) ? htmlspecialchars((string)$m['telefone']) : '<span class="vazio">—</span>' ?></td>
                                                        <td class="num">
                                                            <?= (int)$m['expectativa_votos'] > 0
                                                                ? '<span class="badge badge-votos">' . fmtNum((int)$m['expectativa_votos']) . '</span>'
                                                                : '<span class="vazio">—</span>' ?>
                                                        </td>
                                                        <td class="centro">
                                                            <?= (int)$m['ativo'] === 1
                                                                ? '<span class="badge badge-ativo">Ativo</span>'
                                                                : '<span class="badge badge-inativo">Inativo</span>' ?>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    <?php endif; ?>
                                </div>
                                <?php endforeach; ?>

                                <?php
                                // 2) Exibe membros sem equipe definida (se houver)
                                $mbSemEq = array_values(array_filter(
                                    $membros,
                                    fn($m) => empty($m['equipe_id']) || (int)$m['equipe_id'] === 0
                                ));
                                if ($mbSemEq):
                                    $metaSemEq = array_sum(array_map(fn($m) => (int)($m['expectativa_votos'] ?? 0), $mbSemEq));
                                ?>
                                <div class="bloco-equipe sem-eq">
                                    <div class="bloco-equipe-cab">
                                        <strong>👤 Membros sem equipe definida</strong>
                                        <div>
                                            <span class="badge badge-zero"><?= count($mbSemEq) ?> membro<?= count($mbSemEq) != 1 ? 's' : '' ?></span>
                                            <span class="badge badge-votos">Meta: <?= fmtNum($metaSemEq) ?></span>
                                        </div>
                                    </div>
                                    <table class="tabela-membros">
                                        <thead>
                                            <tr>
                                                <th style="width:45px;" class="centro">#</th>
                                                <th>Nome do Membro</th>
                                                <th>Função / Papel</th>
                                                <th>Bairro</th>
                                                <th>Telefone</th>
                                                <th class="num" style="width:120px;">Expectativa Votos</th>
                                                <th class="centro" style="width:85px;">Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($mbSemEq as $idxM => $m): ?>
                                                <tr>
                                                    <td class="centro"><?= $idxM + 1 ?></td>
                                                    <td>
                                                        <strong><?= htmlspecialchars((string)$m['nome']) ?></strong>
                                                        <?php if (!empty($m['apelido'])): ?>
                                                            <span style="color:#666; font-size:11.5px;">(<?= htmlspecialchars((string)$m['apelido']) ?>)</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><?= !empty($m['funcao']) ? htmlspecialchars((string)$m['funcao']) : '<span class="vazio">—</span>' ?></td>
                                                    <td><?= !empty($m['bairro']) ? htmlspecialchars((string)$m['bairro']) : '<span class="vazio">—</span>' ?></td>
                                                    <td><?= !empty($m['telefone']) ? htmlspecialchars((string)$m['telefone']) : '<span class="vazio">—</span>' ?></td>
                                                    <td class="num">
                                                        <?= (int)$m['expectativa_votos'] > 0
                                                            ? '<span class="badge badge-votos">' . fmtNum((int)$m['expectativa_votos']) . '</span>'
                                                            : '<span class="vazio">—</span>' ?>
                                                    </td>
                                                    <td class="centro">
                                                        <?= (int)$m['ativo'] === 1
                                                            ? '<span class="badge badge-ativo">Ativo</span>'
                                                            : '<span class="badge badge-inativo">Inativo</span>' ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endif; ?>
            <?php endforeach; ?>
        <?php endif; ?>
    </tbody>
</table>

<p style="font-size:11px; color:#888; margin-top:30px; text-align:center;">
    Relatório gerado automaticamente · <?= date('d/m/Y \à\s H:i') ?>
</p>

<?php endif; ?>

<script>
    // ============================================================
    // Cascata: Ano → Candidato → Coordenador → Liderança
    // ============================================================
    (function () {
        const selAno   = document.getElementById('f-ano');
        const selCand  = document.getElementById('f-cand');
        const selCoord = document.getElementById('f-coord');
        const selLider = document.getElementById('f-lider');

        const opcoesLider = selLider ? Array.from(selLider.querySelectorAll('option'))
            .filter(op => op.value !== '0')
            .map(op => ({ value: op.value, text: op.textContent, coord: op.dataset.coord })) : [];

        if (selAno) {
            selAno.addEventListener('change', function () {
                const url = new URL(window.location.href);
                url.searchParams.set('ano', this.value);
                url.searchParams.set('cand', '0');
                url.searchParams.set('coord', '0');
                url.searchParams.set('lider', '0');
                url.searchParams.set('status', 'todas');
                window.location.href = url.toString();
            });
        }

        if (selCand) {
            selCand.addEventListener('change', function () {
                const url = new URL(window.location.href);
                url.searchParams.set('cand', this.value);
                url.searchParams.set('coord', '0');
                url.searchParams.set('lider', '0');
                window.location.href = url.toString();
            });
        }

        if (selCoord && selLider) {
            selCoord.addEventListener('change', function () {
                const coordSel = this.value;
                const liderAtual = selLider.value;

                selLider.innerHTML = '<option value="0">— Todas as lideranças —</option>';
                opcoesLider.forEach(o => {
                    if (coordSel !== '0' && o.coord !== coordSel) return;
                    const opt = document.createElement('option');
                    opt.value = o.value;
                    opt.textContent = o.text;
                    opt.dataset.coord = o.coord;
                    if (o.value === liderAtual) opt.selected = true;
                    selLider.appendChild(opt);
                });
                if (liderAtual !== '0'
                    && !selLider.querySelector(`option[value="${liderAtual}"]`)) {
                    selLider.value = '0';
                }
            });

            selLider.addEventListener('change', function () {
                const opt = this.options[this.selectedIndex];
                if (!opt) return;
                const coord = opt.dataset.coord;
                if (coord && coord !== '0') {
                    selCoord.value = coord;
                }
            });
        }

        // ============================================================
        // Exibir / Ocultar equipes e membros de cada liderança
        // ============================================================
        const botoesGrupo = document.querySelectorAll('.btn-toggle-grupo');
        const btnTodos    = document.getElementById('btn-toggle-todos-membros');

        function atualizarBotaoIndividual(btn, aberto) {
            const eq = parseInt(btn.dataset.eq || '0', 10);
            const mb = parseInt(btn.dataset.mb || '0', 10);
            btn.classList.toggle('aberto', aberto);
            btn.setAttribute('aria-expanded', aberto ? 'true' : 'false');
            btn.innerHTML = '🧩 ' + eq + ' eq. · ' + mb + ' mb. ' + (aberto ? '▴' : '▾');
        }

        function atualizarEstadoBotaoTodos() {
            if (!btnTodos || botoesGrupo.length === 0) return;
            const totalEq = <?= (int)$totalEquipesAll ?>;
            const totalMb = <?= (int)$totalMembrosAll ?>;
            const todosAbertos = Array.from(botoesGrupo).every(b => b.classList.contains('aberto'));
            btnTodos.dataset.aberto = todosAbertos ? '1' : '0';
            btnTodos.innerHTML = todosAbertos
                ? '🙈 Ocultar todas as equipes/membros (' + totalEq.toLocaleString('pt-BR') + ' eq. · ' + totalMb.toLocaleString('pt-BR') + ' mb.)'
                : '👁️ Exibir todas as equipes/membros (' + totalEq.toLocaleString('pt-BR') + ' eq. · ' + totalMb.toLocaleString('pt-BR') + ' mb.)';
        }

        botoesGrupo.forEach(btn => {
            btn.addEventListener('click', function () {
                const targetId = this.dataset.target;
                const row = document.getElementById(targetId);
                if (!row) return;
                const vaiAbrir = !row.classList.contains('visivel');
                row.classList.toggle('visivel', vaiAbrir);
                atualizarBotaoIndividual(this, vaiAbrir);
                atualizarEstadoBotaoTodos();
            });
        });

        if (btnTodos) {
            btnTodos.addEventListener('click', function () {
                const abrirTodos = this.dataset.aberto !== '1';
                botoesGrupo.forEach(btn => {
                    const row = document.getElementById(btn.dataset.target);
                    if (row) {
                        row.classList.toggle('visivel', abrirTodos);
                    }
                    atualizarBotaoIndividual(btn, abrirTodos);
                });
                atualizarEstadoBotaoTodos();
            });
        }
    })();
</script>

</body>
</html>