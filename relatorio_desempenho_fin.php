<?php
// ------------------------------------------------------------
// relatorio_desempenho_fin.php
// Acumula `coordenadores.valor_repassado`, `liderancas.valor_repassado`
// e todos os lançamentos de `pagamentos_equipe` (Coordenador, Lideranças e Membros)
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
// USUÁRIO LOGADO
// ============================================================
$__u = usuarioLogado();
$__perfil = $__u['perfil'] ?? 'consulta';
$__rotuloPerfil = function_exists('rotuloPerfil') ? rotuloPerfil($__perfil) : strtoupper($__perfil);

// ============================================================
// DETECTA TABELAS E COLUNAS NECESSÁRIAS (BLOCOS ISOLADOS)
// ============================================================
$tabelaPagExiste    = false;
$temTabelaMembros   = false;
$temColRepasseCoord = false;
$temColRepasseLider = false;
$temColNumeroVotos  = false;
$temColNomeCandResp = false;

try {
    $tabelaPagExiste = (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote('pagamentos_equipe'))->fetchColumn();
} catch (Exception $e) {
    $tabelaPagExiste = false;
}

try {
    $temTabelaMembros = (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote('lideranca_membros'))->fetchColumn();
} catch (Exception $e) {
    $temTabelaMembros = false;
}

try {
    $colsC = $pdo->query("SHOW COLUMNS FROM coordenadores")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($colsC as $colReal) {
        if (strcasecmp($colReal, 'valor_repassado') === 0) {
            $temColRepasseCoord = true;
            break;
        }
    }
} catch (Exception $e) {
    $temColRepasseCoord = false;
}

try {
    $colsL = $pdo->query("SHOW COLUMNS FROM liderancas")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($colsL as $colReal) {
        if (strcasecmp($colReal, 'valor_repassado') === 0) {
            $temColRepasseLider = true;
            break;
        }
    }
} catch (Exception $e) {
    $temColRepasseLider = false;
}

try {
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
    $temColNumeroVotos = false;
}

// ============================================================
// CONTROLE DE EXECUÇÃO E FILTROS RECEBIDOS
// ============================================================
$filtrou       = isset($_GET['filtrar']);
$numCandidato  = trim((string)($_GET['numero_candidato'] ?? ''));
$anoFiltro     = (int)($_GET['ano'] ?? 0);
$tipoVisao     = $_GET['tipo'] ?? 'todos'; // todos | coordenadores | liderancas | membros
$coordenadorId = (int)($_GET['coordenador_id'] ?? 0);
$ordem         = $_GET['ordem'] ?? 'nome_asc';
$somenteAtivos = $filtrou ? (($_GET['ativos'] ?? '0') === '1') : true;
$busca         = trim((string)($_GET['busca'] ?? ''));

if (!in_array($tipoVisao, ['todos', 'coordenadores', 'liderancas', 'membros'], true)) {
    $tipoVisao = 'todos';
}
if (!in_array($ordem, ['cpv_asc', 'cpv_desc', 'votos_desc', 'repasse_desc', 'meta_desc', 'nome_asc'], true)) {
    $ordem = 'nome_asc';
}

// ============================================================
// LISTAS PARA SELECTS DE FILTRO
// ============================================================
$COLL = 'utf8mb4_general_ci';

$listaAnos = $pdo->query("
    SELECT DISTINCT ano FROM (
        SELECT ano_campanha AS ano FROM coordenadores WHERE ano_campanha IS NOT NULL AND ano_campanha > 0
        UNION
        SELECT DISTINCT ano FROM votos WHERE ano IS NOT NULL AND ano > 0
    ) t
    ORDER BY ano DESC
")->fetchAll(PDO::FETCH_COLUMN);

$listaCandidatos = [];
$mapaCandidatos  = [];
$mapaRotuloCand  = [];

$vNumExpr  = "TRIM(CAST(v.numero AS CHAR)) COLLATE $COLL";
$cNumExpr  = "TRIM(CAST(c.numero_candidato AS CHAR)) COLLATE $COLL";
$vNomeExpr = $temColNomeCandResp
    ? "TRIM(CAST(v.nomeCandidatoResp AS CHAR)) COLLATE $COLL"
    : "NULL";

$whereAnoCandV = ($anoFiltro > 0) ? "AND v.ano = :ano_v" : "";
$whereAnoCandC = ($anoFiltro > 0) ? "AND (c.ano_campanha = :ano_c OR c.ano_campanha IS NULL OR c.ano_campanha = 0)" : "";
$whereAtivoC   = $somenteAtivos ? "AND c.ativo = 1" : "";

if ($temColNumeroVotos) {
    $sqlCandidatos = "
        SELECT
            nums.num AS numero_candidato,
            COALESCE(NULLIF(MAX($vNomeExpr), ''), '') AS nome_candidato,
            COUNT(DISTINCT c.id) AS qtd_coordenadores
        FROM (
            SELECT DISTINCT $vNumExpr AS num
              FROM votos v
             WHERE v.numero IS NOT NULL
               AND TRIM(CAST(v.numero AS CHAR)) <> ''
               AND TRIM(CAST(v.numero AS CHAR)) <> '0'
               $whereAnoCandV
            UNION
            SELECT DISTINCT $cNumExpr AS num
              FROM coordenadores c
             WHERE c.numero_candidato IS NOT NULL
               AND c.numero_candidato > 0
               $whereAnoCandC
        ) nums
        LEFT JOIN votos v
               ON $vNumExpr = nums.num
              $whereAnoCandV
        LEFT JOIN coordenadores c
               ON $cNumExpr = nums.num
              $whereAnoCandC
              $whereAtivoC
        GROUP BY nums.num
        ORDER BY
            CASE WHEN COALESCE(NULLIF(MAX($vNomeExpr), ''), '') = '' THEN 1 ELSE 0 END ASC,
            nome_candidato ASC,
            CAST(nums.num AS UNSIGNED) ASC
    ";

    $stmtCand = $pdo->prepare($sqlCandidatos);
    $paramsCand = [];
    if ($anoFiltro > 0) {
        $paramsCand[':ano_v'] = $anoFiltro;
        $paramsCand[':ano_c'] = $anoFiltro;
    }
    $stmtCand->execute($paramsCand);
    $listaCandidatos = $stmtCand->fetchAll();
} else {
    $sqlCandidatos = "
        SELECT
            $cNumExpr AS numero_candidato,
            '' AS nome_candidato,
            COUNT(DISTINCT c.id) AS qtd_coordenadores
        FROM coordenadores c
        WHERE c.numero_candidato IS NOT NULL
          AND c.numero_candidato > 0
          $whereAnoCandC
        GROUP BY $cNumExpr
        ORDER BY c.numero_candidato ASC
    ";
    $stmtCand = $pdo->prepare($sqlCandidatos);
    $paramsCand = ($anoFiltro > 0) ? [':ano_c' => $anoFiltro] : [];
    $stmtCand->execute($paramsCand);
    $listaCandidatos = $stmtCand->fetchAll();
}

foreach ($listaCandidatos as &$candRow) {
    $numStr  = trim((string)$candRow['numero_candidato']);
    $nomeStr = trim((string)$candRow['nome_candidato']);

    if ($nomeStr === '' || $nomeStr === $numStr) {
        $rotulo = "Candidato Nº {$numStr}";
        $candRow['nome_candidato'] = '';
    } else {
        $rotulo = "{$numStr} — {$nomeStr}";
    }

    $candRow['rotulo']       = $rotulo;
    $mapaCandidatos[$numStr] = $nomeStr;
    $mapaRotuloCand[$numStr] = $rotulo;
}
unset($candRow);

$nomeCandidatoSelecionado = '';
if ($numCandidato !== '') {
    $nomeCandidatoSelecionado = $mapaRotuloCand[$numCandidato] ?? "Candidato Nº {$numCandidato}";
}

if ($numCandidato !== '') {
    $stmtCoordsSel = $pdo->prepare("
        SELECT id, nome, numero_candidato
          FROM coordenadores
         WHERE ativo = 1
           AND numero_candidato = :num_cand
         ORDER BY nome ASC
    ");
    $stmtCoordsSel->execute([':num_cand' => (int)$numCandidato]);
    $listaCoordenadores = $stmtCoordsSel->fetchAll();

    $idsValidos = array_map(fn($x) => (int)$x['id'], $listaCoordenadores);
    if ($coordenadorId > 0 && !in_array($coordenadorId, $idsValidos, true)) {
        $coordenadorId = 0;
    }
} else {
    $listaCoordenadores = $pdo->query("
        SELECT id, nome, numero_candidato
          FROM coordenadores
         WHERE ativo = 1
         ORDER BY nome ASC
    ")->fetchAll();
}

// ============================================================
// FUNÇÕES AUXILIARES DE MÉTRICAS E ORDENAÇÃO
// ============================================================
function enriquecerMetricas(array &$r, array $mapaCandidatos, array $mapaRotuloCand): void {
    $repasse = (float)$r['valor_repassado'];
    $votos   = (int)$r['votos_obtidos'];
    $meta    = (int)$r['meta_votos'];
    $secoes  = (int)$r['qtd_secoes'];
    $numCand = trim((string)($r['numero_candidato'] ?? ''));

    $nomeCand = trim((string)($r['nome_candidato'] ?? ''));
    if ($nomeCand === '' && $numCand !== '' && isset($mapaCandidatos[$numCand])) {
        $nomeCand = $mapaCandidatos[$numCand];
        $r['nome_candidato'] = $nomeCand;
    }

    if ($numCand === '') {
        $r['rotulo_candidato'] = '—';
    } elseif ($nomeCand !== '' && $nomeCand !== $numCand) {
        $r['rotulo_candidato'] = "{$numCand} — {$nomeCand}";
    } elseif (isset($mapaRotuloCand[$numCand])) {
        $r['rotulo_candidato'] = $mapaRotuloCand[$numCand];
    } else {
        $r['rotulo_candidato'] = "Candidato Nº {$numCand}";
    }

    $r['valor_repassado'] = $repasse;
    $r['votos_obtidos']   = $votos;
    $r['meta_votos']      = $meta;
    $r['qtd_secoes']      = $secoes;

    $r['custo_por_voto']  = ($votos > 0) ? ($repasse / $votos) : null;
    $r['votos_por_mil']   = ($repasse > 0) ? (($votos / $repasse) * 1000) : null;
    $r['pct_meta']        = ($meta > 0) ? (($votos / $meta) * 100) : null;
}

function compararItens(array $a, array $b, string $ordem): int {
    switch ($ordem) {
        case 'cpv_desc':
            $ca = $a['custo_por_voto'] ?? -1;
            $cb = $b['custo_por_voto'] ?? -1;
            if ($ca === $cb) return $b['valor_repassado'] <=> $a['valor_repassado'];
            return $cb <=> $ca;

        case 'votos_desc':
            if ($a['votos_obtidos'] === $b['votos_obtidos']) {
                return ($a['custo_por_voto'] ?? INF) <=> ($b['custo_por_voto'] ?? INF);
            }
            return $b['votos_obtidos'] <=> $a['votos_obtidos'];

        case 'repasse_desc':
            if ($a['valor_repassado'] === $b['valor_repassado']) {
                return $b['votos_obtidos'] <=> $a['votos_obtidos'];
            }
            return $b['valor_repassado'] <=> $a['valor_repassado'];

        case 'meta_desc':
            $ma = $a['pct_meta'] ?? -1;
            $mb = $b['pct_meta'] ?? -1;
            return $mb <=> $ma;

        case 'cpv_asc':
            $aValido = ($a['valor_repassado'] > 0 && $a['votos_obtidos'] > 0);
            $bValido = ($b['valor_repassado'] > 0 && $b['votos_obtidos'] > 0);
            if ($aValido && !$bValido) return -1;
            if (!$aValido && $bValido) return 1;
            if ($aValido && $bValido) {
                if (abs($a['custo_por_voto'] - $b['custo_por_voto']) > 0.0001) {
                    return $a['custo_por_voto'] <=> $b['custo_por_voto'];
                }
            }
            return $b['votos_obtidos'] <=> $a['votos_obtidos'];

        case 'nome_asc':
        default:
            return strcasecmp($a['nome_agente'], $b['nome_agente']);
    }
}

// ============================================================
// CONSULTAS HIERÁRQUICAS (COORDENADOR -> LIDERANÇAS -> MEMBROS -> SUBTOTAL)
// ============================================================
$grupos             = [];
$totalRegistros     = 0;
$totalInvestido     = 0.0;
$totalPagoCoord     = 0.0;
$totalPagoLider     = 0.0;
$totalPagoMembro    = 0.0;
$totalVotos         = 0;
$totalMeta          = 0;
$totalSecoes        = 0;
$investidoComVoto   = 0.0;
$votosComRepasse    = 0;

if ($filtrou && ($tabelaPagExiste || $temColRepasseLider || $temColRepasseCoord) && $temColNumeroVotos) {
    // --------------------------------------------------------
    // 0. CARREGA E AGREGA TODOS OS PAGAMENTOS DE `pagamentos_equipe`
    // --------------------------------------------------------
    $pagPorCoord          = []; // [cid => float]
    $pagDiretoLider       = []; // [lid => float]
    $pagMembrosPorLider   = []; // [lid => float]
    $listaMembrosPorLider = []; // [lid => [ ['membro_id'=>, 'nome_agente'=>, 'valor_repassado'=>, 'qtd_pagamentos'=>, 'ativo'=>] ]]

    if ($tabelaPagExiste) {
        $whereP  = [];
        $paramsP = [];

        if ($anoFiltro > 0) {
            $whereP[]            = "p.ano_campanha = :ano_pag";
            $paramsP[':ano_pag'] = $anoFiltro;
        }
        if ($numCandidato !== '') {
            $whereP[]             = "p.numero_candidato = :cand_pag";
            $paramsP[':cand_pag'] = (int)$numCandidato;
        }
        if ($coordenadorId > 0) {
            $whereP[]            = "p.coordenador_id = :cid_pag";
            $paramsP[':cid_pag'] = $coordenadorId;
        }

        $sqlWhereP = $whereP ? ('WHERE ' . implode(' AND ', $whereP)) : '';

        $joinMembro = $temTabelaMembros
            ? "LEFT JOIN lideranca_membros m ON m.id = p.membro_id"
            : "";
        $colMembro  = $temTabelaMembros
            ? "m.nome AS membro_nome, m.apelido AS membro_apelido, COALESCE(m.ativo, 1) AS membro_ativo"
            : "NULL AS membro_nome, NULL AS membro_apelido, 1 AS membro_ativo";

        $sqlPag = "
            SELECT p.coordenador_id,
                   p.lider_id,
                   p.membro_id,
                   p.tipo_favorecido,
                   SUM(p.valor) AS total_pago,
                   COUNT(*) AS qtd_pagamentos,
                   $colMembro
              FROM pagamentos_equipe p
              $joinMembro
              $sqlWhereP
             GROUP BY p.coordenador_id, p.lider_id, p.membro_id, p.tipo_favorecido
                      " . ($temTabelaMembros ? ", m.nome, m.apelido, m.ativo" : "") . "
        ";

        $stmtPag = $pdo->prepare($sqlPag);
        $stmtPag->execute($paramsP);

        foreach ($stmtPag->fetchAll() as $pRow) {
            $cid   = (int)$pRow['coordenador_id'];
            $lid   = (int)($pRow['lider_id'] ?? 0);
            $mid   = (int)($pRow['membro_id'] ?? 0);
            $tipoF = strtolower(trim((string)$pRow['tipo_favorecido']));
            $val   = (float)$pRow['total_pago'];
            $qtd   = (int)$pRow['qtd_pagamentos'];

            if ($tipoF === 'coordenador') {
                $pagPorCoord[$cid] = ($pagPorCoord[$cid] ?? 0.0) + $val;
            } elseif ($tipoF === 'lideranca' && $lid > 0) {
                $pagDiretoLider[$lid] = ($pagDiretoLider[$lid] ?? 0.0) + $val;
            } elseif ($tipoF === 'membro' && $lid > 0) {
                $ativoM = (int)($pRow['membro_ativo'] ?? 1);
                if ($somenteAtivos && $ativoM === 0) {
                    continue;
                }
                $nomeM = trim((string)($pRow['membro_nome'] ?? 'Membro #' . $mid));
                $apelM = trim((string)($pRow['membro_apelido'] ?? ''));
                $nomeExibM = $apelM !== '' ? "{$nomeM} ({$apelM})" : $nomeM;

                if ($busca !== '' && $tipoVisao === 'membros') {
                    if (stripos($nomeExibM, $busca) === false) {
                        continue;
                    }
                }

                $pagMembrosPorLider[$lid] = ($pagMembrosPorLider[$lid] ?? 0.0) + $val;
                $listaMembrosPorLider[$lid][] = [
                    'membro_id'       => $mid,
                    'nome_agente'     => $nomeExibM,
                    'valor_repassado' => $val,
                    'qtd_pagamentos'  => $qtd,
                    'ativo'           => $ativoM,
                ];
            }
        }
    }

    // --------------------------------------------------------
    // 1. BUSCA COORDENADORES
    // --------------------------------------------------------
    $whereC  = [];
    $paramsC = [];

    if ($somenteAtivos) {
        $whereC[] = "c.ativo = 1";
    }
    if ($numCandidato !== '') {
        $whereC[]             = "c.numero_candidato = :num_cand";
        $paramsC[':num_cand'] = (int)$numCandidato;
    }
    if ($coordenadorId > 0) {
        $whereC[]        = "c.id = :cid";
        $paramsC[':cid'] = $coordenadorId;
    }
    if ($busca !== '' && $tipoVisao !== 'membros') {
        $whereC[] = "(c.nome LIKE :busca1 OR EXISTS (
            SELECT 1 FROM liderancas l2
             WHERE l2.coordenador_id = c.id
               AND l2.nome LIKE :busca2
               " . ($somenteAtivos ? "AND l2.ativo = 1" : "") . "
        ))";
        $paramsC[':busca1'] = '%' . $busca . '%';
        $paramsC[':busca2'] = '%' . $busca . '%';
    }

    if ($anoFiltro > 0) {
        $condAnoJoinC         = "AND v.ano = :ano_voto";
        $paramsC[':ano_voto'] = $anoFiltro;
    } else {
        $condAnoJoinC = "AND (c.ano_campanha IS NULL OR c.ano_campanha = 0 OR v.ano = c.ano_campanha)";
    }

    $sqlWhereC = $whereC ? 'WHERE ' . implode(' AND ', $whereC) : '';

    $colRepasseCoordSql = $temColRepasseCoord
        ? "COALESCE(c.valor_repassado, 0) AS repasse_cadastro_coord"
        : "0 AS repasse_cadastro_coord";
    $groupRepasseCoordSql = $temColRepasseCoord ? ", c.valor_repassado" : "";

    $sqlC = "
        SELECT
            'Coordenador' AS tipo,
            c.id AS coordenador_id,
            c.id AS agente_id,
            c.nome AS nome_agente,
            c.nome AS nome_coordenador,
            COALESCE(CAST(c.numero_candidato AS CHAR), '') AS numero_candidato,
            NULLIF(MAX($vNomeExpr), '') AS nome_candidato,
            COALESCE(NULLIF(:ano_exib, 0), c.ano_campanha) AS ano,
            c.ativo,
            COALESCE(c.expectativa_votos, 0) AS meta_votos,
            $colRepasseCoordSql,
            COUNT(DISTINCT CONCAT(cs.numeroZona, '-', cs.numeroSecao)) AS qtd_secoes,
            COALESCE(SUM(v.qtdVotos), 0) AS votos_obtidos
        FROM coordenadores c
        LEFT JOIN coordenador_secao cs
               ON cs.coordenador_id = c.id
        LEFT JOIN votos v
               ON v.numeroZona  = cs.numeroZona
              AND v.numeroSecao = cs.numeroSecao
              AND $vNumExpr = $cNumExpr
              $condAnoJoinC
        $sqlWhereC
        GROUP BY
            c.id, c.nome, c.numero_candidato, c.ano_campanha,
            c.ativo, c.expectativa_votos $groupRepasseCoordSql
    ";

    $paramsC[':ano_exib'] = $anoFiltro;
    $stmtC = $pdo->prepare($sqlC);
    $stmtC->execute($paramsC);
    $coordenadoresRows = $stmtC->fetchAll();

    foreach ($coordenadoresRows as $row) {
        $cid = (int)$row['coordenador_id'];
        $repCadCoord = (float)($row['repasse_cadastro_coord'] ?? 0.0);
        $repPagCoord = $pagPorCoord[$cid] ?? 0.0;

        $row['repasse_cadastro_coord'] = $repCadCoord;
        $row['repasse_pag_coord']      = $repPagCoord;
        $row['valor_repassado']        = $repCadCoord + $repPagCoord;

        enriquecerMetricas($row, $mapaCandidatos, $mapaRotuloCand);

        $grupos[$cid] = [
            'coordenador' => $row,
            'liderancas'  => [],
            'subtotal'    => [],
        ];
    }

    // --------------------------------------------------------
    // 2. BUSCA LIDERANÇAS E ANEXA AO RESPECTIVO COORDENADOR
    // --------------------------------------------------------
    if (in_array($tipoVisao, ['todos', 'liderancas', 'membros'], true)) {
        $whereL  = [];
        $paramsL = [];

        if ($somenteAtivos) {
            $whereL[] = "l.ativo = 1";
            $whereL[] = "c.ativo = 1";
        }
        if ($numCandidato !== '') {
            $whereL[]             = "c.numero_candidato = :num_cand";
            $paramsL[':num_cand'] = (int)$numCandidato;
        }
        if ($coordenadorId > 0) {
            $whereL[]        = "l.coordenador_id = :cid";
            $paramsL[':cid'] = $coordenadorId;
        }
        if ($busca !== '' && $tipoVisao !== 'membros') {
            $whereL[]          = "(l.nome LIKE :busca OR c.nome LIKE :busca)";
            $paramsL[':busca'] = '%' . $busca . '%';
        }

        if ($anoFiltro > 0) {
            $condAnoJoinL         = "AND v.ano = :ano_voto";
            $paramsL[':ano_voto'] = $anoFiltro;
        } else {
            $condAnoJoinL = "AND (c.ano_campanha IS NULL OR c.ano_campanha = 0 OR v.ano = c.ano_campanha)";
        }

        $sqlWhereL = $whereL ? 'WHERE ' . implode(' AND ', $whereL) : '';

        $colRepasseLiderSql = $temColRepasseLider
            ? "COALESCE(l.valor_repassado, 0) AS repasse_cadastro_lider"
            : "0 AS repasse_cadastro_lider";

        $groupRepasseLiderSql = $temColRepasseLider
            ? ", l.valor_repassado"
            : "";

        $sqlL = "
            SELECT
                'Liderança' AS tipo,
                l.coordenador_id AS coordenador_id,
                l.id AS agente_id,
                l.nome AS nome_agente,
                c.nome AS nome_coordenador,
                COALESCE(CAST(c.numero_candidato AS CHAR), '') AS numero_candidato,
                NULLIF(MAX($vNomeExpr), '') AS nome_candidato,
                COALESCE(NULLIF(:ano_exib, 0), c.ano_campanha) AS ano,
                l.ativo,
                COALESCE(l.expectativa_votos, 0) AS meta_votos,
                $colRepasseLiderSql,
                COUNT(DISTINCT CONCAT(ls.numeroZona, '-', ls.numeroSecao)) AS qtd_secoes,
                COALESCE(SUM(v.qtdVotos), 0) AS votos_obtidos
            FROM liderancas l
            INNER JOIN coordenadores c
                    ON c.id = l.coordenador_id
            LEFT JOIN lider_secao ls
                   ON ls.lider_id = l.id
            LEFT JOIN votos v
                   ON v.numeroZona  = ls.numeroZona
                  AND v.numeroSecao = ls.numeroSecao
                  AND $vNumExpr = $cNumExpr
                  $condAnoJoinL
            $sqlWhereL
            GROUP BY
                l.id, l.coordenador_id, l.nome, c.nome, c.numero_candidato, c.ano_campanha,
                l.ativo, l.expectativa_votos $groupRepasseLiderSql
        ";

        $paramsL[':ano_exib'] = $anoFiltro;
        $stmtL = $pdo->prepare($sqlL);
        $stmtL->execute($paramsL);

        foreach ($stmtL->fetchAll() as $rowL) {
            $cid = (int)$rowL['coordenador_id'];
            $lid = (int)$rowL['agente_id'];

            $membrosLid = $listaMembrosPorLider[$lid] ?? [];

            // No modo "Somente Membros", ignora lideranças sem membros com repasse
            if ($tipoVisao === 'membros' && empty($membrosLid)) {
                continue;
            }

            $repCadLider = (float)($rowL['repasse_cadastro_lider'] ?? 0.0);
            $repPagLider = $pagDiretoLider[$lid] ?? 0.0;
            $repMembros  = $pagMembrosPorLider[$lid] ?? 0.0;

            $rowL['repasse_cadastro_lider'] = $repCadLider;
            $rowL['repasse_pag_lider']      = $repPagLider;
            $rowL['repasse_direto_lider']   = $repCadLider + $repPagLider;
            $rowL['repasse_membros']        = $repMembros;
            $rowL['valor_repassado']        = ($tipoVisao === 'membros')
                ? $repMembros
                : ($repCadLider + $repPagLider + $repMembros);
            $rowL['membros_pagos']          = $membrosLid;

            usort($rowL['membros_pagos'], fn($a, $b) => $b['valor_repassado'] <=> $a['valor_repassado']);

            enriquecerMetricas($rowL, $mapaCandidatos, $mapaRotuloCand);

            if (isset($grupos[$cid])) {
                $grupos[$cid]['liderancas'][] = $rowL;
            }
        }
    }

    if ($tipoVisao === 'liderancas' || $tipoVisao === 'membros') {
        $grupos = array_filter($grupos, fn($g) => count($g['liderancas']) > 0);
    }

    // --------------------------------------------------------
    // 3. CALCULA SUBTOTAL DE CADA GRUPO
    // --------------------------------------------------------
    foreach ($grupos as $cid => &$g) {
        usort($g['liderancas'], fn($a, $b) => compararItens($a, $b, $ordem));

        $coord = $g['coordenador'];
        $incluirCoordNaSoma = ($tipoVisao === 'todos' || $tipoVisao === 'coordenadores');
        $somenteMembrosMode = ($tipoVisao === 'membros');

        $subPagoCoord    = $incluirCoordNaSoma ? $coord['valor_repassado'] : 0.0;
        $subPagoLider    = 0.0;
        $subPagoMembro   = 0.0;
        $subVotos        = $incluirCoordNaSoma ? $coord['votos_obtidos'] : 0;
        $subMeta         = $incluirCoordNaSoma ? $coord['meta_votos']    : 0;
        $subSecoes       = $incluirCoordNaSoma ? $coord['qtd_secoes']    : 0;
        $qtdMembrosPagos = 0;

        if ($incluirCoordNaSoma) {
            $totalRegistros++;
            if ($coord['valor_repassado'] > 0 && $coord['votos_obtidos'] > 0) {
                $investidoComVoto += $coord['valor_repassado'];
                $votosComRepasse  += $coord['votos_obtidos'];
            }
        }

        foreach ($g['liderancas'] as $lid) {
            $qtdMembrosLid = count($lid['membros_pagos']);
            $qtdMembrosPagos += $qtdMembrosLid;

            if ($somenteMembrosMode) {
                $subPagoMembro  += $lid['repasse_membros'];
                $totalRegistros += $qtdMembrosLid;
            } else {
                $subPagoLider  += $lid['repasse_direto_lider'];
                $subPagoMembro += $lid['repasse_membros'];
                $subVotos      += $lid['votos_obtidos'];
                $subMeta       += $lid['meta_votos'];
                $subSecoes     += $lid['qtd_secoes'];
                $totalRegistros++;

                if ($lid['valor_repassado'] > 0 && $lid['votos_obtidos'] > 0) {
                    $investidoComVoto += $lid['valor_repassado'];
                    $votosComRepasse  += $lid['votos_obtidos'];
                }
            }
        }

        $subRepasse = $subPagoCoord + $subPagoLider + $subPagoMembro;

        $g['subtotal'] = [
            'nome_agente'       => $coord['nome_agente'],
            'qtd_liderancas'    => count($g['liderancas']),
            'qtd_membros_pagos' => $qtdMembrosPagos,
            'qtd_secoes'        => $subSecoes,
            'pago_coord'        => $subPagoCoord,
            'pago_lider'        => $subPagoLider,
            'pago_membro'       => $subPagoMembro,
            'valor_repassado'   => $subRepasse,
            'meta_votos'        => $subMeta,
            'votos_obtidos'     => $subVotos,
            'pct_meta'          => ($subMeta > 0) ? (($subVotos / $subMeta) * 100) : null,
            'custo_por_voto'    => ($subVotos > 0) ? ($subRepasse / $subVotos) : null,
            'votos_por_mil'     => ($subRepasse > 0) ? (($subVotos / $subRepasse) * 1000) : null,
        ];

        $totalInvestido  += $subRepasse;
        $totalPagoCoord  += $subPagoCoord;
        $totalPagoLider  += $subPagoLider;
        $totalPagoMembro += $subPagoMembro;
        $totalVotos      += $subVotos;
        $totalMeta       += $subMeta;
        $totalSecoes     += $subSecoes;
    }
    unset($g);

    uasort($grupos, fn($ga, $gb) => compararItens($ga['subtotal'], $gb['subtotal'], $ordem));
}

$cpvMedioGeral    = ($totalVotos > 0) ? ($totalInvestido / $totalVotos) : 0.0;
$cpvMedioComVerba = ($votosComRepasse > 0) ? ($investidoComVoto / $votosComRepasse) : 0.0;
$pctMetaGeral     = ($totalMeta > 0) ? (($totalVotos / $totalMeta) * 100) : 0.0;

function renderBadgeDesempenho(float $repasse, int $votos, ?float $cpv, float $cpvMedioComVerba): array {
    if ($repasse <= 0 && $votos > 0) {
        return ['', '<span class="status-eficiencia ef-otima">Sem repasse (Orgânico)</span>'];
    }
    if ($repasse > 0 && $votos <= 0) {
        return ['cpv-vermelho', '<span class="status-eficiencia ef-alta">Sem votos apurados</span>'];
    }
    if ($cpv !== null && $cpvMedioComVerba > 0) {
        if ($cpv <= $cpvMedioComVerba * 0.85) {
            return ['cpv-verde', '<span class="status-eficiencia ef-otima">Alta eficiência</span>'];
        }
        if ($cpv <= $cpvMedioComVerba * 1.35) {
            return ['cpv-amarelo', '<span class="status-eficiencia ef-media">Dentro da média</span>'];
        }
        return ['cpv-vermelho', '<span class="status-eficiencia ef-alta">Custo elevado</span>'];
    }
    if ($cpv !== null) {
        return ['cpv-verde', '<span class="status-eficiencia ef-otima">Apurado</span>'];
    }
    return ['', '<span class="status-eficiencia ef-neutro">Sem dados</span>'];
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Desempenho Financeiro e Votos Obtidos</title>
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

    /* Barra usuário */
    .barra-usuario {
        background: #fff; padding: 10px 16px; border-radius: 8px;
        box-shadow: 0 1px 3px rgba(0,0,0,.08);
        display: flex; align-items: center; gap: 12px; flex-wrap: wrap;
        font-size: 13.5px; margin-bottom: 18px;
        border-left: 5px solid #0069d9;
    }
    .perfil-tag {
        font-size: 10px; padding: 2px 8px; border-radius: 8px;
        font-weight: bold; letter-spacing: .5px;
        background: #e6f0fa; color: #0069d9;
    }

    /* Alertas */
    .alerta {
        padding: 13px 16px; border-radius: 6px; margin-bottom: 18px;
        font-size: 14px; border-left: 5px solid #dc3545; background: #f8d7da; color: #721c24;
    }
    .alerta.info {
        border-left-color: #0069d9; background: #e8f2ff; color: #0c4a8c;
    }
    .alerta pre {
        background: #fff; padding: 10px; border-radius: 4px;
        margin: 8px 0 0; font-size: 12.5px; overflow-x: auto; color: #333;
    }

    /* KPIs */
    .kpis {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(195px, 1fr));
        gap: 14px;
        margin-bottom: 22px;
    }
    .kpi {
        background: #fff; border-radius: 8px; padding: 14px 18px;
        box-shadow: 0 1px 3px rgba(0,0,0,.08);
        border-left: 5px solid #0069d9;
    }
    .kpi .rotulo { font-size: 11px; text-transform: uppercase; color: #666; letter-spacing: .7px; }
    .kpi .valor  { font-size: 22px; font-weight: bold; color: #0069d9; margin-top: 4px; }
    .kpi .sub    { font-size: 11.5px; color: #777; margin-top: 4px; line-height: 1.35; }
    .kpi.verde   { border-left-color: #28a745; } .kpi.verde .valor   { color: #28a745; }
    .kpi.roxo    { border-left-color: #6f42c1; } .kpi.roxo .valor    { color: #6f42c1; }
    .kpi.laranja { border-left-color: #fd7e14; } .kpi.laranja .valor { color: #fd7e14; }
    .kpi.teal    { border-left-color: #20c997; } .kpi.teal .valor    { color: #20c997; }

    /* Filtros */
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
    .btn-cinza { background: #6c757d; color: #fff; }
    .btn-cinza:hover { background: #5a6268; }
    .btn-outline {
        background: #fff; color: #333; border: 1px solid #ced4da;
    }
    .btn-outline:hover { background: #f1f3f5; }

    /* Tabela Hierárquica */
    .tabela-wrap {
        background: #fff; border-radius: 8px;
        box-shadow: 0 1px 4px rgba(0,0,0,.08); overflow-x: auto;
    }
    table { width: 100%; border-collapse: collapse; }
    th, td { padding: 10px 11px; border-bottom: 1px solid #e9ecef; text-align: left; font-size: 13px; vertical-align: middle; }
    th { background: #0069d9; color: #fff; font-size: 12px; text-transform: uppercase; letter-spacing: .4px; white-space: nowrap; }

    tr.linha-coordenador td {
        background: #f4f8fe;
        border-top: 2px solid #c5daf5;
    }
    tr.linha-coordenador:hover td { background: #eaf2fd; }

    tr.linha-lideranca td {
        background: #fff;
    }
    tr.linha-lideranca:hover td { background: #fafbfd; }

    tr.linha-membro td {
        background: #fcfaff;
        font-size: 12.5px;
        color: #475569;
        padding-top: 7px;
        padding-bottom: 7px;
    }
    tr.linha-membro:hover td { background: #f5f0ff; }

    .indent-lider {
        padding-left: 20px;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .indent-membro {
        padding-left: 42px;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .indent-membro-direto {
        padding-left: 8px;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .indent-seta {
        color: #8b5cf6;
        font-weight: bold;
    }

    tr.linha-subtotal td {
        background: #eef2f7;
        font-weight: bold;
        border-top: 1px dashed #9fb6d4;
        border-bottom: 3px solid #cbd5e1;
        color: #1e293b;
        font-size: 13px;
    }

    tfoot td {
        background: #dbeafe;
        font-weight: bold;
        border-top: 2px solid #0069d9;
        font-size: 13.5px;
        color: #0f172a;
    }

    .num { text-align: right; white-space: nowrap; }
    .centro { text-align: center; }

    /* Badges */
    .tipo-badge {
        display: inline-block; padding: 3px 9px; border-radius: 10px;
        font-size: 11px; font-weight: bold; text-transform: uppercase;
    }
    .tipo-coord  { background: #d0e4fb; color: #004a99; }
    .tipo-lid    { background: #d4f5dd; color: #1c7a34; }
    .tipo-membro { background: #ede8fb; color: #5a2ca0; font-size: 10px; }
    .tipo-sub    { background: #cbd5e1; color: #1e293b; }

    .status-eficiencia {
        display: inline-block; padding: 3px 9px; border-radius: 12px;
        font-size: 11px; font-weight: bold; white-space: nowrap;
    }
    .ef-otima   { background: #d4edda; color: #155724; }
    .ef-media   { background: #fff3cd; color: #856404; }
    .ef-alta    { background: #f8d7da; color: #721c24; }
    .ef-neutro  { background: #e9ecef; color: #495057; }

    .cpv-destaque { font-weight: bold; font-size: 14px; }
    .cpv-verde    { color: #198754; }
    .cpv-amarelo  { color: #b7791f; }
    .cpv-vermelho { color: #dc3545; }

    .barra-meta {
        width: 80px; height: 8px; background: #e2e8f0; border-radius: 4px;
        overflow: hidden; display: inline-block; vertical-align: middle; margin-left: 6px;
    }
    .barra-meta > span { display: block; height: 100%; background: #28a745; }

    .detalhe-repasse {
        display: block;
        font-size: 11px;
        color: #64748b;
        font-weight: normal;
        margin-top: 2px;
    }

    @media print {
        .no-print { display: none !important; }
        body { margin: 0; background: #fff; }
        .tabela-wrap, .kpi { box-shadow: none; border: 1px solid #ddd; }
        th { background: #333 !important; color: #fff !important; -webkit-print-color-adjust: exact; }
        tr.linha-coordenador td, tr.linha-subtotal td { -webkit-print-color-adjust: exact; }
    }
</style>
</head>
<body>

<div class="topo-links no-print">
    <div>
        <a href="index_card.php" class="link-voltar">&larr; Voltar ao menu</a>
        <a href="pagamentos_equipe.php" class="link-voltar">💸 Lançar / Atualizar pagamentos da equipe</a>
    </div>
    <?php if ($filtrou): ?>
        <button type="button" class="btn btn-outline" onclick="window.print()">🖨️ Imprimir / PDF</button>
    <?php endif; ?>
</div>

<h1>📊 Relatório de Desempenho — Votos vs. Repasse Financeiro</h1>
<div class="subtitulo">
    Apuração hierárquica acumulando <code>liderancas.valor_repassado</code> e todos os pagamentos registrados para <strong>Coordenadores</strong>, <strong>Lideranças</strong> e <strong>Membros de Grupo</strong>, com cálculo de <strong>Custo por Voto (CPV)</strong>.
</div>

<div class="barra-usuario no-print">
    <span>👤 <strong><?= htmlspecialchars($__u['nome'] ?? '—') ?></strong></span>
    <span class="perfil-tag"><?= htmlspecialchars($__rotuloPerfil) ?></span>
    <?php if ($filtrou && $numCandidato !== ''): ?>
        <span>🗳️ Candidato: <strong><?= htmlspecialchars($nomeCandidatoSelecionado) ?></strong></span>
    <?php endif; ?>
    <?php if ($filtrou && $cpvMedioComVerba > 0): ?>
        <span style="margin-left:auto; font-size:13px; color:#555;">
            Referência CPV médio (com verba e votos):
            <strong style="color:#0069d9;">R$ <?= number_format($cpvMedioComVerba, 2, ',', '.') ?> / voto</strong>
        </span>
    <?php endif; ?>
</div>

<?php if (!$tabelaPagExiste && !$temColRepasseLider && !$temColRepasseCoord): ?>
    <div class="alerta">
        <strong>Nenhuma fonte financeira encontrada no banco de dados.</strong>
        Crie a tabela <code>pagamentos_equipe</code> ou a coluna <code>liderancas.valor_repassado</code> antes de acessar este relatório.
    </div>
<?php elseif (!$temColNumeroVotos): ?>
    <div class="alerta">
        <strong>Coluna <code>numero</code> não identificada na tabela <code>votos</code>.</strong>
        Colunas encontradas em <code>votos</code>:
        <pre><?= htmlspecialchars(implode(', ', $colsVotos ?? [])) ?></pre>
    </div>
<?php else: ?>

    <!-- Filtros -->
    <form method="get" action="relatorio_desempenho_fin.php" class="card-filtro no-print" id="form-filtros">
        <input type="hidden" name="filtrar" value="1">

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
                $numC     = (string)$cand['numero_candidato'];
                $rotulo   = (string)$cand['rotulo'];
                $qtdCoord = (int)($cand['qtd_coordenadores'] ?? 0);
            ?>
                <option value="<?= htmlspecialchars($numC) ?>" <?= $numCandidato === $numC ? 'selected' : '' ?>>
                    <?= htmlspecialchars($rotulo . ' (' . $qtdCoord . ' coord.)') ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="tipo">Exibir:</label>
        <select name="tipo" id="tipo">
            <option value="todos" <?= $tipoVisao === 'todos' ? 'selected' : '' ?>>Coordenadores, Lideranças e Membros</option>
            <option value="coordenadores" <?= $tipoVisao === 'coordenadores' ? 'selected' : '' ?>>Somente Coordenadores</option>
            <option value="liderancas" <?= $tipoVisao === 'liderancas' ? 'selected' : '' ?>>Somente Lideranças e Membros</option>
            <option value="membros" <?= $tipoVisao === 'membros' ? 'selected' : '' ?>>Somente Membros</option>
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

        <label for="ordem">Ordenar equipes:</label>
        <select name="ordem" id="ordem">
            <option value="nome_asc" <?= $ordem === 'nome_asc' ? 'selected' : '' ?>>Nome (A-Z)</option>
            <option value="cpv_asc" <?= $ordem === 'cpv_asc' ? 'selected' : '' ?>>Menor Custo/Voto (Mais eficientes)</option>
            <option value="cpv_desc" <?= $ordem === 'cpv_desc' ? 'selected' : '' ?>>Maior Custo/Voto (Alerta)</option>
            <option value="votos_desc" <?= $ordem === 'votos_desc' ? 'selected' : '' ?>>Mais Votos Obtidos</option>
            <option value="repasse_desc" <?= $ordem === 'repasse_desc' ? 'selected' : '' ?>>Maior Valor Repassado</option>
            <option value="meta_desc" <?= $ordem === 'meta_desc' ? 'selected' : '' ?>>Maior % da Meta</option>
        </select>

        <label for="busca">Buscar:</label>
        <input type="text" name="busca" id="busca" value="<?= htmlspecialchars($busca) ?>" placeholder="Nome...">

        <label style="font-weight:normal; cursor:pointer;">
            <input type="checkbox" name="ativos" value="1" <?= $somenteAtivos ? 'checked' : '' ?>>
            Ativos
        </label>

        <button type="submit" class="btn btn-azul">🔎 Filtrar</button>
        <a href="relatorio_desempenho_fin.php" class="btn btn-cinza">Limpar</a>
    </form>

    <?php if (!$filtrou): ?>
        <div class="alerta info">
            ℹ️ Selecione os filtros desejados acima (como <strong>Candidato</strong>, <strong>Ano</strong> ou <strong>Coordenador</strong>) e clique em <strong>🔎 Filtrar</strong> para exibir o relatório.
        </div>
    <?php else: ?>

        <!-- KPIs Consolidados -->
        <div class="kpis">
            <div class="kpi">
                <div class="rotulo">Equipes / Agentes</div>
                <div class="valor"><?= number_format(count($grupos), 0, ',', '.') ?> <span style="font-size:14px; font-weight:normal; color:#666;">coord.</span></div>
                <div class="sub"><?= number_format($totalRegistros, 0, ',', '.') ?> registro(s) · <?= number_format($totalSecoes, 0, ',', '.') ?> seção(ões)</div>
            </div>

            <div class="kpi roxo">
                <div class="rotulo">Total Repassado (Acumulado)</div>
                <div class="valor">R$ <?= number_format($totalInvestido, 2, ',', '.') ?></div>
                <div class="sub">
                    Coord.: R$ <?= number_format($totalPagoCoord, 2, ',', '.') ?> ·
                    Líd.: R$ <?= number_format($totalPagoLider, 2, ',', '.') ?> ·
                    Memb.: R$ <?= number_format($totalPagoMembro, 2, ',', '.') ?>
                </div>
            </div>

            <div class="kpi verde">
                <div class="rotulo">Votos Apurados</div>
                <div class="valor"><?= number_format($totalVotos, 0, ',', '.') ?></div>
                <div class="sub">
                    Meta: <?= number_format($totalMeta, 0, ',', '.') ?>
                    (<?= number_format($pctMetaGeral, 1, ',', '.') ?>%)
                </div>
            </div>

            <div class="kpi laranja">
                <div class="rotulo">Custo Médio / Voto</div>
                <div class="valor">
                    <?= $cpvMedioGeral > 0 ? 'R$ ' . number_format($cpvMedioGeral, 2, ',', '.') : '—' ?>
                </div>
                <div class="sub">
                    Com verba: <?= $cpvMedioComVerba > 0 ? 'R$ ' . number_format($cpvMedioComVerba, 2, ',', '.') : '—' ?>
                </div>
            </div>

            <div class="kpi teal">
                <div class="rotulo">Rendimento Médio</div>
                <div class="valor">
                    <?= $totalInvestido > 0 ? number_format(($totalVotos / $totalInvestido) * 1000, 1, ',', '.') : '0,0' ?>
                </div>
                <div class="sub">votos a cada R$ 1.000,00</div>
            </div>
        </div>

        <!-- Tabela Hierárquica: Coordenador -> Lideranças -> Membros -> Subtotal -->
        <div class="tabela-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width:55px;">#</th>
                        <th style="width:115px;">Papel</th>
                        <th>Nome</th>
                        <th>Candidato / Vínculo</th>
                        <th class="centro">Seções</th>
                        <th class="num">Repasse (R$)</th>
                        <th class="num">Meta</th>
                        <th class="num">Votos Obtidos</th>
                        <th class="num">% Meta</th>
                        <th class="num">Custo / Voto</th>
                        <th class="num">Votos / R$ 1 mil</th>
                        <th class="centro">Desempenho</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$grupos): ?>
                        <tr>
                            <td colspan="12" style="text-align:center; padding:26px; color:#777;">
                                Nenhum registro encontrado para os filtros selecionados.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php
                        $numGrupo = 1;
                        foreach ($grupos as $g):
                            $coord = $g['coordenador'];
                            $lids  = $g['liderancas'];
                            $sub   = $g['subtotal'];

                            $labelCand = $coord['rotulo_candidato'] ?? '—';

                            // 1) LINHA DO COORDENADOR
                            if ($tipoVisao === 'todos' || $tipoVisao === 'coordenadores'):
                                [$classeCpvC, $badgeHtmlC] = renderBadgeDesempenho(
                                    $coord['valor_repassado'],
                                    $coord['votos_obtidos'],
                                    $coord['custo_por_voto'],
                                    $cpvMedioComVerba
                                );
                                $largMetaC = ($coord['pct_meta'] !== null) ? min(100, max(0, $coord['pct_meta'])) : 0;

                                $partesCoord = [];
                                if (($coord['repasse_cadastro_coord'] ?? 0) > 0) {
                                    $partesCoord[] = 'Cad.: R$ ' . number_format($coord['repasse_cadastro_coord'], 2, ',', '.');
                                }
                                if (($coord['repasse_pag_coord'] ?? 0) > 0) {
                                    $partesCoord[] = 'Pgtos: R$ ' . number_format($coord['repasse_pag_coord'], 2, ',', '.');
                                }
                        ?>
                            <tr class="linha-coordenador">
                                <td><strong><?= $numGrupo ?></strong></td>
                                <td>
                                    <span class="tipo-badge tipo-coord">Coordenador</span>
                                </td>
                                <td>
                                    <strong style="font-size:13.5px; color:#0f172a;">
                                        👔 <?= htmlspecialchars($coord['nome_agente']) ?>
                                    </strong>
                                    <?php if ((int)$coord['ativo'] === 0): ?>
                                        <span style="font-size:11px; color:#dc3545;">(Inativo)</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span style="font-size:12px; color:#555;">
                                        <?= htmlspecialchars($labelCand) ?>
                                        <?= !empty($coord['ano']) ? ' (' . (int)$coord['ano'] . ')' : '' ?>
                                    </span>
                                </td>
                                <td class="centro"><?= number_format($coord['qtd_secoes'], 0, ',', '.') ?></td>
                                <td class="num">
                                    <strong>R$ <?= number_format($coord['valor_repassado'], 2, ',', '.') ?></strong>
                                    <?php if (count($partesCoord) > 1): ?>
                                        <span class="detalhe-repasse"><?= implode(' + ', $partesCoord) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= $coord['meta_votos'] > 0 ? number_format($coord['meta_votos'], 0, ',', '.') : '—' ?></td>
                                <td class="num">
                                    <strong style="color:#0069d9; font-size:14px;">
                                        <?= number_format($coord['votos_obtidos'], 0, ',', '.') ?>
                                    </strong>
                                </td>
                                <td class="num">
                                    <?php if ($coord['pct_meta'] !== null): ?>
                                        <?= number_format($coord['pct_meta'], 1, ',', '.') ?>%
                                        <span class="barra-meta">
                                            <span style="width:<?= number_format($largMetaC, 1, '.', '') ?>%;"></span>
                                        </span>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td class="num">
                                    <?php if ($coord['custo_por_voto'] !== null): ?>
                                        <span class="cpv-destaque <?= $classeCpvC ?>">
                                            R$ <?= number_format($coord['custo_por_voto'], 2, ',', '.') ?>
                                        </span>
                                    <?php else: ?>
                                        <span style="color:#999;">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="num">
                                    <?= $coord['votos_por_mil'] !== null ? number_format($coord['votos_por_mil'], 1, ',', '.') : '—' ?>
                                </td>
                                <td class="centro"><?= $badgeHtmlC ?></td>
                            </tr>
                        <?php
                            endif;

                            // 2) LINHAS DAS LIDERANÇAS E SEUS MEMBROS PAGOS
                            if (in_array($tipoVisao, ['todos', 'liderancas', 'membros'], true)):
                                $idxLid = 1;
                                foreach ($lids as $lid):
                                    $codLid = $numGrupo . '.' . $idxLid++;

                                    if ($tipoVisao !== 'membros'):
                                        [$classeCpvL, $badgeHtmlL] = renderBadgeDesempenho(
                                            $lid['valor_repassado'],
                                            $lid['votos_obtidos'],
                                            $lid['custo_por_voto'],
                                            $cpvMedioComVerba
                                        );
                                        $largMetaL = ($lid['pct_meta'] !== null) ? min(100, max(0, $lid['pct_meta'])) : 0;

                                        $partesLider = [];
                                        if ($lid['repasse_cadastro_lider'] > 0) {
                                            $partesLider[] = 'Cad.: R$ ' . number_format($lid['repasse_cadastro_lider'], 2, ',', '.');
                                        }
                                        if ($lid['repasse_pag_lider'] > 0) {
                                            $partesLider[] = 'Pgtos: R$ ' . number_format($lid['repasse_pag_lider'], 2, ',', '.');
                                        }
                                        if ($lid['repasse_membros'] > 0) {
                                            $partesLider[] = 'Memb.: R$ ' . number_format($lid['repasse_membros'], 2, ',', '.');
                                        }
                        ?>
                            <tr class="linha-lideranca">
                                <td style="color:#888; font-size:12px;"><?= $codLid ?></td>
                                <td>
                                    <span class="tipo-badge tipo-lid">Liderança</span>
                                </td>
                                <td>
                                    <span class="indent-lider">
                                        <span class="indent-seta">↳</span>
                                        <span><strong><?= htmlspecialchars($lid['nome_agente']) ?></strong></span>
                                        <?php if ((int)$lid['ativo'] === 0): ?>
                                            <span style="font-size:11px; color:#dc3545;">(Inativo)</span>
                                        <?php endif; ?>
                                    </span>
                                </td>
                                <td>
                                    <span style="font-size:11.5px; color:#777;">
                                        Coord.: <?= htmlspecialchars($coord['nome_agente']) ?>
                                    </span>
                                </td>
                                <td class="centro"><?= number_format($lid['qtd_secoes'], 0, ',', '.') ?></td>
                                <td class="num">
                                    <strong>R$ <?= number_format($lid['valor_repassado'], 2, ',', '.') ?></strong>
                                    <?php if ($lid['repasse_cadastro_lider'] > 0 || count($partesLider) > 1): ?>
                                        <span class="detalhe-repasse">
                                            <?= implode(' + ', $partesLider) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= $lid['meta_votos'] > 0 ? number_format($lid['meta_votos'], 0, ',', '.') : '—' ?></td>
                                <td class="num">
                                    <strong style="color:#0069d9;">
                                        <?= number_format($lid['votos_obtidos'], 0, ',', '.') ?>
                                    </strong>
                                </td>
                                <td class="num">
                                    <?php if ($lid['pct_meta'] !== null): ?>
                                        <?= number_format($lid['pct_meta'], 1, ',', '.') ?>%
                                        <span class="barra-meta">
                                            <span style="width:<?= number_format($largMetaL, 1, '.', '') ?>%;"></span>
                                        </span>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td class="num">
                                    <?php if ($lid['custo_por_voto'] !== null): ?>
                                        <span class="cpv-destaque <?= $classeCpvL ?>">
                                            R$ <?= number_format($lid['custo_por_voto'], 2, ',', '.') ?>
                                        </span>
                                    <?php else: ?>
                                        <span style="color:#999;">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="num">
                                    <?= $lid['votos_por_mil'] !== null ? number_format($lid['votos_por_mil'], 1, ',', '.') : '—' ?>
                                </td>
                                <td class="centro"><?= $badgeHtmlL ?></td>
                            </tr>
                        <?php
                                    endif;

                            // 2.1) LINHAS DOS MEMBROS QUE RECEBERAM REPASSE NESTA LIDERANÇA
                            $idxMem = 1;
                            foreach ($lid['membros_pagos'] as $mem):
                        ?>
                            <tr class="linha-membro">
                                <td style="color:#888; font-size:11.5px;"><?= $codLid . '.' . $idxMem++ ?></td>
                                <td>
                                    <span class="tipo-badge tipo-membro">Membro</span>
                                </td>
                                <td>
                                    <span class="<?= $tipoVisao === 'membros' ? 'indent-membro-direto' : 'indent-membro' ?>">
                                        <span class="indent-seta">↳</span>
                                        <span><strong><?= htmlspecialchars($mem['nome_agente']) ?></strong></span>
                                        <?php if ((int)$mem['ativo'] === 0): ?>
                                            <span style="font-size:10.5px; color:#dc3545;">(Inativo)</span>
                                        <?php endif; ?>
                                    </span>
                                </td>
                                <td>
                                    <span style="font-size:11.5px; color:#64748b;">
                                        Líd.: <strong><?= htmlspecialchars($lid['nome_agente']) ?></strong>
                                        · Coord.: <?= htmlspecialchars($coord['nome_agente']) ?>
                                        (<?= (int)$mem['qtd_pagamentos'] ?> pgto.)
                                    </span>
                                </td>
                                <td class="centro" style="color:#aaa;">—</td>
                                <td class="num" style="color:#5a2ca0; font-weight:bold;">
                                    R$ <?= number_format($mem['valor_repassado'], 2, ',', '.') ?>
                                </td>
                                <td class="num" style="color:#aaa;">—</td>
                                <td class="num" style="color:#aaa;">—</td>
                                <td class="num" style="color:#aaa;">—</td>
                                <td class="num" style="color:#aaa;">—</td>
                                <td class="num" style="color:#aaa;">—</td>
                                <td class="centro" style="color:#aaa;">—</td>
                            </tr>
                        <?php
                            endforeach;
                                endforeach;
                            endif;

                            // 3) SUBTOTAL DA EQUIPE
                            if ($tipoVisao !== 'coordenadores'):
                                [$classeCpvS, $badgeHtmlS] = renderBadgeDesempenho(
                                    $sub['valor_repassado'],
                                    $sub['votos_obtidos'],
                                    $sub['custo_por_voto'],
                                    $cpvMedioComVerba
                                );
                                $largMetaS = ($sub['pct_meta'] !== null) ? min(100, max(0, $sub['pct_meta'])) : 0;
                        ?>
                            <tr class="linha-subtotal">
                                <td></td>
                                <td>
                                    <span class="tipo-badge tipo-sub">Subtotal</span>
                                </td>
                                <td colspan="2">
                                    Subtotal — Equipe <?= htmlspecialchars($coord['nome_agente']) ?>
                                    <span style="font-weight:normal; font-size:12px; color:#475569;">
                                        <?php if ($tipoVisao === 'membros'): ?>
                                            (<?= (int)$sub['qtd_membros_pagos'] ?> membro(s))
                                        <?php else: ?>
                                            (<?= $tipoVisao === 'todos' ? 'Coordenador + ' : '' ?><?= (int)$sub['qtd_liderancas'] ?> liderança(s)<?= $sub['qtd_membros_pagos'] > 0 ? ' + ' . (int)$sub['qtd_membros_pagos'] . ' membro(s)' : '' ?>)
                                        <?php endif; ?>
                                    </span>
                                </td>
                                <td class="centro"><?= $tipoVisao === 'membros' ? '—' : number_format($sub['qtd_secoes'], 0, ',', '.') ?></td>
                                <td class="num">
                                    R$ <?= number_format($sub['valor_repassado'], 2, ',', '.') ?>
                                    <?php if ($tipoVisao !== 'membros'): ?>
                                        <span class="detalhe-repasse">
                                            C: R$ <?= number_format($sub['pago_coord'], 2, ',', '.') ?> ·
                                            L: R$ <?= number_format($sub['pago_lider'], 2, ',', '.') ?> ·
                                            M: R$ <?= number_format($sub['pago_membro'], 2, ',', '.') ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= ($tipoVisao !== 'membros' && $sub['meta_votos'] > 0) ? number_format($sub['meta_votos'], 0, ',', '.') : '—' ?></td>
                                <td class="num" style="color:#0053b3; font-size:14px;">
                                    <?= $tipoVisao === 'membros' ? '—' : number_format($sub['votos_obtidos'], 0, ',', '.') ?>
                                </td>
                                <td class="num">
                                    <?php if ($tipoVisao !== 'membros' && $sub['pct_meta'] !== null): ?>
                                        <?= number_format($sub['pct_meta'], 1, ',', '.') ?>%
                                        <span class="barra-meta">
                                            <span style="width:<?= number_format($largMetaS, 1, '.', '') ?>%;"></span>
                                        </span>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td class="num">
                                    <?php if ($tipoVisao !== 'membros' && $sub['custo_por_voto'] !== null): ?>
                                        <span class="cpv-destaque <?= $classeCpvS ?>">
                                            R$ <?= number_format($sub['custo_por_voto'], 2, ',', '.') ?>
                                        </span>
                                    <?php else: ?>
                                        <span style="color:#64748b;">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="num">
                                    <?= ($tipoVisao !== 'membros' && $sub['votos_por_mil'] !== null) ? number_format($sub['votos_por_mil'], 1, ',', '.') : '—' ?>
                                </td>
                                <td class="centro"><?= $tipoVisao === 'membros' ? '—' : $badgeHtmlS ?></td>
                            </tr>
                        <?php
                            endif;
                            $numGrupo++;
                        endforeach;
                        ?>
                    <?php endif; ?>
                </tbody>
                <?php if ($grupos): ?>
                    <tfoot>
                        <tr>
                            <td colspan="4">
                                TOTAL GERAL CONSOLIDADO (<?= count($grupos) ?> coordenador(es) · <?= $totalRegistros ?> registro(s))
                            </td>
                            <td class="centro"><?= $tipoVisao === 'membros' ? '—' : number_format($totalSecoes, 0, ',', '.') ?></td>
                            <td class="num">
                                R$ <?= number_format($totalInvestido, 2, ',', '.') ?>
                                <span class="detalhe-repasse">
                                    Coord.: R$ <?= number_format($totalPagoCoord, 2, ',', '.') ?> ·
                                    Líd.: R$ <?= number_format($totalPagoLider, 2, ',', '.') ?> ·
                                    Memb.: R$ <?= number_format($totalPagoMembro, 2, ',', '.') ?>
                                </span>
                            </td>
                            <td class="num"><?= ($tipoVisao !== 'membros' && $totalMeta > 0) ? number_format($totalMeta, 0, ',', '.') : '—' ?></td>
                            <td class="num"><?= $tipoVisao === 'membros' ? '—' : number_format($totalVotos, 0, ',', '.') ?></td>
                            <td class="num"><?= ($tipoVisao !== 'membros' && $totalMeta > 0) ? number_format($pctMetaGeral, 1, ',', '.') . '%' : '—' ?></td>
                            <td class="num">
                                <?= ($tipoVisao !== 'membros' && $cpvMedioGeral > 0) ? 'R$ ' . number_format($cpvMedioGeral, 2, ',', '.') : '—' ?>
                            </td>
                            <td class="num">
                                <?= ($tipoVisao !== 'membros' && $totalInvestido > 0) ? number_format(($totalVotos / $totalInvestido) * 1000, 1, ',', '.') : '—' ?>
                            </td>
                            <td class="centro">—</td>
                        </tr>
                    </tfoot>
                <?php endif; ?>
            </table>
        </div>

    <?php endif; ?>

<?php endif; ?>

<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/i18n/pt-BR.js"></script>
<script>
(function () {
    if (typeof jQuery === 'undefined' || typeof jQuery.fn.select2 === 'undefined') return;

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
})();
</script>

</body>
</html>