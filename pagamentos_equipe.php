<?php
// ------------------------------------------------------------
// pagamentos_equipe.php — Pagamentos a Coordenadores, Lideranças e Membros
// ------------------------------------------------------------
require_once __DIR__ . '/conn_eleicoes.php';
require_once __DIR__ . '/auth.php';
date_default_timezone_set('America/Sao_Paulo');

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
$__podeEditar   = (($__ehSuper || $__ehAdminNivel) && $__ehDono);

$__rotuloPerfil = function_exists('rotuloPerfil') ? rotuloPerfil($__perfil) : strtoupper($__perfil);
$__classePerfil = function_exists('classePerfil') ? classePerfil($__perfil) : ('perfil-' . $__perfil);

// ============================================================
// VERIFICAÇÃO DAS TABELAS
// ============================================================
$temTabelaPag = (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote('pagamentos_equipe'))->fetchColumn();
$temTabelaMem = (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote('lideranca_membros'))->fetchColumn();

// ============================================================
// ENDPOINTS AJAX
// ============================================================
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!$temTabelaPag) {
            throw new Exception('A tabela pagamentos_equipe ainda não foi criada no banco de dados.');
        }

        $acao = $_GET['ajax'];

        // 1. CARREGAR ESTRUTURA E LANÇAMENTOS
        if ($acao === 'carregar') {
            $coordenadores = $pdo->query("
                SELECT id, nome, telefone, numero_candidato, ano_campanha
                  FROM coordenadores
                 ORDER BY ano_campanha DESC, numero_candidato ASC, nome ASC
            ")->fetchAll();

            $liderancas = $pdo->query("
                SELECT id, coordenador_id, nome, telefone
                  FROM liderancas
                 ORDER BY nome ASC
            ")->fetchAll();

            $membros = [];
            if ($temTabelaMem) {
                $membros = $pdo->query("
                    SELECT id, lider_id, nome, apelido, comunidade_bairro, ativo
                      FROM lideranca_membros
                     ORDER BY ativo DESC, nome ASC
                ")->fetchAll();
            }

            // Filtros da listagem
            $where  = [];
            $params = [];

            $fTipo  = trim($_GET['tipo'] ?? '');
            $fCoord = (int)($_GET['coordenador_id'] ?? 0);
            $fLider = (int)($_GET['lider_id'] ?? 0);
            $fDest  = trim($_GET['destinacao'] ?? '');
            $fIni   = trim($_GET['data_ini'] ?? '');
            $fFim   = trim($_GET['data_fim'] ?? '');

            if (in_array($fTipo, ['coordenador', 'lideranca', 'membro'], true)) {
                $where[] = "p.tipo_favorecido = :tipo";
                $params[':tipo'] = $fTipo;
            }
            if ($fCoord > 0) {
                $where[] = "p.coordenador_id = :cid";
                $params[':cid'] = $fCoord;
            }
            if ($fLider > 0) {
                $where[] = "p.lider_id = :lid";
                $params[':lid'] = $fLider;
            }
            if ($fDest !== '') {
                $where[] = "p.destinacao = :dest";
                $params[':dest'] = $fDest;
            }
            if ($fIni !== '') {
                $where[] = "p.data_pagamento >= :dini";
                $params[':dini'] = $fIni;
            }
            if ($fFim !== '') {
                $where[] = "p.data_pagamento <= :dfim";
                $params[':dfim'] = $fFim;
            }

            $sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

            $joinMembro = $temTabelaMem
                ? "LEFT JOIN lideranca_membros m ON m.id = p.membro_id"
                : "";
            $colMembro  = $temTabelaMem
                ? "m.nome AS membro_nome, m.apelido AS membro_apelido"
                : "NULL AS membro_nome, NULL AS membro_apelido";

            $sql = "
                SELECT p.*,
                       c.nome AS coordenador_nome,
                       l.nome AS lider_nome,
                       $colMembro
                  FROM pagamentos_equipe p
                  LEFT JOIN coordenadores c ON c.id = p.coordenador_id
                  LEFT JOIN liderancas l    ON l.id = p.lider_id
                  $joinMembro
                  $sqlWhere
                 ORDER BY p.data_pagamento DESC, p.id DESC
            ";
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $pagamentos = $st->fetchAll();

            // KPIs sobre os resultados filtrados
            $totGeral = 0.0;
            $totCoord = 0.0;
            $totLider = 0.0;
            $totMem   = 0.0;

            foreach ($pagamentos as $item) {
                $v = (float)$item['valor'];
                $totGeral += $v;
                if ($item['tipo_favorecido'] === 'coordenador') $totCoord += $v;
                elseif ($item['tipo_favorecido'] === 'lideranca') $totLider += $v;
                elseif ($item['tipo_favorecido'] === 'membro') $totMem += $v;
            }

            echo json_encode([
                'ok'            => true,
                'coordenadores' => $coordenadores,
                'liderancas'    => $liderancas,
                'membros'       => $membros,
                'pagamentos'    => $pagamentos,
                'kpis'          => [
                    'total_geral'       => $totGeral,
                    'total_coordenador' => $totCoord,
                    'total_lideranca'   => $totLider,
                    'total_membro'      => $totMem,
                    'qtd_lancamentos'   => count($pagamentos),
                ],
            ]);
            exit;
        }

        // 2. SALVAR / EDITAR PAGAMENTO
        if ($acao === 'salvar') {
            if (!$__podeEditar) throw new Exception('Sem permissão para registrar pagamentos.');

            $id        = (int)($_POST['id'] ?? 0);
            $tipo      = trim($_POST['tipo_favorecido'] ?? '');
            $coordId   = (int)($_POST['coordenador_id'] ?? 0);
            $liderId   = (int)($_POST['lider_id'] ?? 0);
            $membroId  = (int)($_POST['membro_id'] ?? 0);
            $dataPag   = trim($_POST['data_pagamento'] ?? '');
            $valorRaw  = str_replace(['.', ','], ['', '.'], trim($_POST['valor'] ?? '0'));
            $valor     = (float)$valorRaw;
            $dest      = trim($_POST['destinacao'] ?? '');
            $forma     = trim($_POST['forma_pagamento'] ?? 'PIX');
            $compRef   = trim($_POST['comprovante_ref'] ?? '');
            $obs       = trim($_POST['observacoes'] ?? '');

            if (!in_array($tipo, ['coordenador', 'lideranca', 'membro'], true)) {
                throw new Exception('Selecione o nível hierárquico do favorecido.');
            }
            if ($coordId <= 0) {
                throw new Exception('Selecione o Coordenador.');
            }
            if (($tipo === 'lideranca' || $tipo === 'membro') && $liderId <= 0) {
                throw new Exception('Selecione a Liderança.');
            }
            if ($tipo === 'membro' && $membroId <= 0) {
                throw new Exception('Selecione o Membro do grupo.');
            }
            if ($dataPag === '') {
                throw new Exception('Informe a data do pagamento.');
            }
            if ($valor <= 0) {
                throw new Exception('Informe um valor maior que zero.');
            }
            if ($dest === '') {
                throw new Exception('Informe a destinação do pagamento.');
            }

            $stC = $pdo->prepare("SELECT ano_campanha, numero_candidato FROM coordenadores WHERE id = :id");
            $stC->execute([':id' => $coordId]);
            $coordRow = $stC->fetch();
            if (!$coordRow) {
                throw new Exception('Coordenador não encontrado.');
            }

            if ($tipo === 'coordenador') {
                $liderId  = null;
                $membroId = null;
            } elseif ($tipo === 'lideranca') {
                $membroId = null;
            }

            $usuarioCad = (string)($__u['nome'] ?? $__u['login'] ?? 'admin');

            if ($id > 0) {
                $st = $pdo->prepare("
                    UPDATE pagamentos_equipe
                       SET ano_campanha     = :ano,
                           numero_candidato = :cand,
                           tipo_favorecido  = :tipo,
                           coordenador_id   = :cid,
                           lider_id         = :lid,
                           membro_id        = :mid,
                           data_pagamento   = :dt,
                           valor            = :val,
                           destinacao       = :dest,
                           forma_pagamento  = :forma,
                           comprovante_ref  = :comp,
                           observacoes      = :obs
                     WHERE id = :id
                ");
                $st->execute([
                    ':ano'   => (int)$coordRow['ano_campanha'],
                    ':cand'  => (int)$coordRow['numero_candidato'],
                    ':tipo'  => $tipo,
                    ':cid'   => $coordId,
                    ':lid'   => $liderId,
                    ':mid'   => $membroId,
                    ':dt'    => $dataPag,
                    ':val'   => $valor,
                    ':dest'  => $dest,
                    ':forma' => $forma,
                    ':comp'  => $compRef !== '' ? $compRef : null,
                    ':obs'   => $obs !== '' ? $obs : null,
                    ':id'    => $id,
                ]);
                echo json_encode(['ok' => true, 'msg' => 'Pagamento atualizado com sucesso.']);
            } else {
                $st = $pdo->prepare("
                    INSERT INTO pagamentos_equipe
                        (ano_campanha, numero_candidato, tipo_favorecido, coordenador_id, lider_id, membro_id,
                         data_pagamento, valor, destinacao, forma_pagamento, comprovante_ref, observacoes, usuario_cadastro)
                    VALUES
                        (:ano, :cand, :tipo, :cid, :lid, :mid,
                         :dt, :val, :dest, :forma, :comp, :obs, :usr)
                ");
                $st->execute([
                    ':ano'   => (int)$coordRow['ano_campanha'],
                    ':cand'  => (int)$coordRow['numero_candidato'],
                    ':tipo'  => $tipo,
                    ':cid'   => $coordId,
                    ':lid'   => $liderId,
                    ':mid'   => $membroId,
                    ':dt'    => $dataPag,
                    ':val'   => $valor,
                    ':dest'  => $dest,
                    ':forma' => $forma,
                    ':comp'  => $compRef !== '' ? $compRef : null,
                    ':obs'   => $obs !== '' ? $obs : null,
                    ':usr'   => $usuarioCad,
                ]);
                echo json_encode(['ok' => true, 'msg' => 'Pagamento registrado com sucesso.']);
            }
            exit;
        }

        // 3. EXCLUIR PAGAMENTO
        if ($acao === 'excluir') {
            if (!$__podeEditar) throw new Exception('Sem permissão para excluir pagamentos.');
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception('Lançamento inválido.');

            $st = $pdo->prepare("DELETE FROM pagamentos_equipe WHERE id = :id");
            $st->execute([':id' => $id]);
            echo json_encode(['ok' => true, 'msg' => 'Lançamento excluído.']);
            exit;
        }

        throw new Exception('Ação desconhecida.');
    } catch (Exception $e) {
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
<title>Pagamentos da Equipe — Eleições PE</title>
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
        border-left: 5px solid #0d9488;
    }
    .perfil-tag {
        font-size: 10px; padding: 2px 8px; border-radius: 8px;
        font-weight: bold; letter-spacing: .5px; background: #e6f0fa; color: #0069d9;
    }
    .perfil-tag.perfil-super { background: #dc3545; color: #fff; }
    .perfil-tag.perfil-admin { background: #fff3cd; color: #856404; }

    .cabecalho-pagina {
        background: #ffffff;
        border-left: 6px solid #0d9488;
        border-radius: 8px;
        padding: 16px 20px;
        box-shadow: 0 1px 4px rgba(0,0,0,.08);
        margin-bottom: 20px;
    }
    .cabecalho-pagina h1 {
        margin: 0 0 6px 0;
        font-size: 22px;
        color: #0f766e;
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
        margin-bottom: 22px;
    }
    .kpi {
        background: #fff;
        border-radius: 8px;
        padding: 14px 20px;
        box-shadow: 0 1px 3px rgba(0,0,0,.1);
        min-width: 200px;
        flex: 1;
        border-left: 5px solid #0d9488;
    }
    .kpi .rotulo { font-size: 11.5px; text-transform: uppercase; color: #666; letter-spacing: .8px; font-weight: bold; }
    .kpi .valor  { font-size: 24px; font-weight: bold; color: #0f766e; margin-top: 4px; }
    .kpi .mini   { font-size: 11.5px; color: #777; margin-top: 4px; }
    .kpi.azul    { border-left-color: #0069d9; } .kpi.azul .valor  { color: #0069d9; }
    .kpi.verde   { border-left-color: #28a745; } .kpi.verde .valor { color: #1e7e34; }
    .kpi.roxo    { border-left-color: #6f42c1; } .kpi.roxo .valor  { color: #59359a; }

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

    /* Formulário */
    .form-pag {
        background: #edf8f7;
        border: 1px solid #ccebe8;
        border-radius: 8px;
        padding: 16px;
    }
    .grid-form-1 {
        display: grid;
        grid-template-columns: 1fr 1.4fr 1.4fr 1.4fr;
        gap: 12px;
        margin-bottom: 12px;
    }
    .grid-form-2 {
        display: grid;
        grid-template-columns: 1fr 1fr 1.5fr 1fr 1.5fr;
        gap: 12px;
        margin-bottom: 12px;
    }
    .campo label {
        display: block;
        font-size: 12px;
        font-weight: bold;
        margin-bottom: 4px;
        color: #333;
    }
    .campo input, .campo select {
        width: 100%;
        padding: 8px 10px;
        border: 1px solid #ccc;
        border-radius: 4px;
        font-size: 13.5px;
        font-family: inherit;
        background: #fff;
    }
    .campo select:disabled {
        background: #e9ecef;
        color: #888;
    }

    .form-rodape {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        margin-top: 8px;
    }

    /* Filtros */
    .barra-filtros {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        align-items: flex-end;
        margin-bottom: 16px;
        background: #f8fafc;
        padding: 12px;
        border-radius: 6px;
        border: 1px solid #e2e8f0;
    }
    .barra-filtros .campo { min-width: 150px; }

    /* Botões */
    .btn {
        display: inline-block;
        padding: 8px 14px;
        border-radius: 4px;
        border: none;
        cursor: pointer;
        font-size: 13px;
        font-weight: bold;
        font-family: inherit;
        text-decoration: none;
    }
    .btn:disabled { opacity: .6; cursor: not-allowed; }
    .btn-salvar   { background: #0d9488; color: #fff; } .btn-salvar:hover   { background: #0f766e; }
    .btn-cancelar { background: #6c757d; color: #fff; } .btn-cancelar:hover { background: #5a6268; }
    .btn-editar   { background: #0069d9; color: #fff; font-size: 12px; padding: 5px 9px; } .btn-editar:hover { background: #0053b3; }
    .btn-excluir  { background: #dc3545; color: #fff; font-size: 12px; padding: 5px 9px; } .btn-excluir:hover { background: #b02a37; }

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
    th { background: #0d9488; color: #fff; }
    tr:nth-child(even) { background: #f9fcfc; }
    tr:hover { background: #ebf8f7; }
    .num { text-align: right; white-space: nowrap; }

    .badge {
        display: inline-block;
        padding: 3px 8px;
        border-radius: 12px;
        font-size: 11px;
        font-weight: bold;
    }
    .badge-coord  { background: #d6e8ff; color: #0056b3; }
    .badge-lider  { background: #d4f5dd; color: #1c7a34; }
    .badge-membro { background: #ede5ff; color: #59359a; }
    .badge-dest   { background: #e6f7f5; color: #0f766e; border: 1px solid #bce8e4; }

    .alerta-erro {
        background: #f8d7da;
        color: #721c24;
        border: 1px solid #f5c6cb;
        padding: 14px 16px;
        border-radius: 6px;
        font-size: 14px;
        margin-bottom: 18px;
    }

    @media (max-width: 950px) {
        .grid-form-1, .grid-form-2 { grid-template-columns: 1fr 1fr; }
    }
    @media (max-width: 600px) {
        .grid-form-1, .grid-form-2 { grid-template-columns: 1fr; }
    }
</style>
</head>
<body>

<div class="topo-acoes">
    <a href="index_card.php" class="link-voltar">&larr; Voltar ao Menu Principal</a>
    <button type="button" class="btn btn-cancelar" onclick="window.close();">✖ Fechar esta aba</button>
</div>

<div class="barra-usuario">
    <span>👤 Olá, <strong><?= htmlspecialchars($__u['nome'] ?? '—') ?></strong></span>
    <span class="perfil-tag <?= htmlspecialchars($__classePerfil) ?>"><?= htmlspecialchars($__rotuloPerfil) ?></span>
</div>

<div class="cabecalho-pagina">
    <h1>💸 Pagamentos da Equipe (Coordenadores, Lideranças e Membros)</h1>
    <p>Controle hierárquico de valores pagos individualmente a cada integrante, com registro de data e destinação.</p>
</div>

<?php if (!$temTabelaPag): ?>
    <div class="alerta-erro">
        ⚠️ <strong>Tabela não encontrada:</strong> Execute o comando SQL <code>CREATE TABLE pagamentos_equipe</code> no banco de dados antes de usar esta página.
    </div>
<?php else: ?>

<!-- KPIs -->
<div class="kpis">
    <div class="kpi">
        <div class="rotulo">Total Geral Pago</div>
        <div class="valor" id="kpi-total">R$ 0,00</div>
        <div class="mini" id="kpi-qtd">0 lançamento(s)</div>
    </div>
    <div class="kpi azul">
        <div class="rotulo">Coordenadores</div>
        <div class="valor" id="kpi-coord">R$ 0,00</div>
        <div class="mini" id="kpi-coord-pct">0% do total</div>
    </div>
    <div class="kpi verde">
        <div class="rotulo">Lideranças</div>
        <div class="valor" id="kpi-lider">R$ 0,00</div>
        <div class="mini" id="kpi-lider-pct">0% do total</div>
    </div>
    <div class="kpi roxo">
        <div class="rotulo">Membros de Grupo</div>
        <div class="valor" id="kpi-membro">R$ 0,00</div>
        <div class="mini" id="kpi-membro-pct">0% do total</div>
    </div>
</div>

<!-- FORMULÁRIO DE LANÇAMENTO -->
<?php if ($__podeEditar): ?>
<div class="card-box">
    <h2 id="titulo-form">+ Registrar Novo Pagamento</h2>

    <form id="form-pagamento" class="form-pag">
        <input type="hidden" id="p-id" value="0">

        <div class="grid-form-1">
            <div class="campo">
                <label for="p-tipo">1. Nível do Favorecido *</label>
                <select id="p-tipo" required>
                    <option value="coordenador">👔 Coordenador</option>
                    <option value="lideranca">🤝 Liderança</option>
                    <option value="membro">👤 Membro de Grupo</option>
                </select>
            </div>

            <div class="campo">
                <label for="p-coord">2. Coordenador *</label>
                <select id="p-coord" required>
                    <option value="">Selecione...</option>
                </select>
            </div>

            <div class="campo">
                <label for="p-lider">3. Liderança</label>
                <select id="p-lider" disabled>
                    <option value="">— Não aplicável —</option>
                </select>
            </div>

            <div class="campo">
                <label for="p-membro">4. Membro do Grupo</label>
                <select id="p-membro" disabled>
                    <option value="">— Não aplicável —</option>
                </select>
            </div>
        </div>

        <div class="grid-form-2">
            <div class="campo">
                <label for="p-data">Data do Pagamento *</label>
                <input type="date" id="p-data" required value="<?= date('Y-m-d') ?>">
            </div>

            <div class="campo">
                <label for="p-valor">Valor (R$) *</label>
                <input type="text" id="p-valor" required placeholder="0,00">
            </div>

            <div class="campo">
                <label for="p-destinacao">Destinação *</label>
                <select id="p-destinacao" required>
                    <option value="">Selecione a destinação...</option>
                    <option value="Ajuda de Custo / Mobilização">Ajuda de Custo / Mobilização</option>
                    <option value="Combustível">Combustível</option>
                    <option value="Transporte / Locação">Transporte / Locação</option>
                    <option value="Material Gráfico / Divulgação">Material Gráfico / Divulgação</option>
                    <option value="Alimentação / Estrutura">Alimentação / Estrutura</option>
                    <option value="Impulsionamento / Mídia">Impulsionamento / Mídia</option>
                    <option value="Outros">Outros</option>
                </select>
            </div>

            <div class="campo">
                <label for="p-forma">Forma</label>
                <select id="p-forma">
                    <option value="PIX">PIX</option>
                    <option value="Dinheiro">Dinheiro</option>
                    <option value="Transferência">Transferência</option>
                    <option value="Cartão">Cartão</option>
                    <option value="Outro">Outro</option>
                </select>
            </div>

            <div class="campo">
                <label for="p-comprovante">Chave PIX / Nº Recibo</label>
                <input type="text" id="p-comprovante" maxlength="150" placeholder="Opcional">
            </div>
        </div>

        <div class="campo" style="margin-bottom:8px;">
            <label for="p-obs">Observações / Detalhamento da Destinação</label>
            <input type="text" id="p-obs" maxlength="500" placeholder="Ex: Referente à semana 1, combustível carro de som, reunião no bairro...">
        </div>

        <div class="form-rodape">
            <span id="msg-form" style="font-size:13px;font-weight:bold;"></span>
            <div style="display:flex;gap:8px;">
                <button type="button" class="btn btn-cancelar" id="btn-cancelar-edicao" style="display:none;">Cancelar Edição</button>
                <button type="submit" class="btn btn-salvar" id="btn-salvar">Salvar Pagamento</button>
            </div>
        </div>
    </form>
</div>
<?php endif; ?>

<!-- EXTRATO E FILTROS -->
<div class="card-box">
    <h2>Extrato de Pagamentos Realizados</h2>

    <div class="barra-filtros">
        <div class="campo">
            <label for="f-tipo">Nível</label>
            <select id="f-tipo">
                <option value="">Todos os níveis</option>
                <option value="coordenador">Coordenador</option>
                <option value="lideranca">Liderança</option>
                <option value="membro">Membro</option>
            </select>
        </div>

        <div class="campo" style="min-width:200px;">
            <label for="f-coord">Coordenador</label>
            <select id="f-coord">
                <option value="0">Todos</option>
            </select>
        </div>

        <div class="campo" style="min-width:200px;">
            <label for="f-lider">Liderança</label>
            <select id="f-lider">
                <option value="0">Todas</option>
            </select>
        </div>

        <div class="campo">
            <label for="f-destinacao">Destinação</label>
            <select id="f-destinacao">
                <option value="">Todas</option>
                <option value="Ajuda de Custo / Mobilização">Ajuda de Custo / Mobilização</option>
                <option value="Combustível">Combustível</option>
                <option value="Transporte / Locação">Transporte / Locação</option>
                <option value="Material Gráfico / Divulgação">Material Gráfico / Divulgação</option>
                <option value="Alimentação / Estrutura">Alimentação / Estrutura</option>
                <option value="Impulsionamento / Mídia">Impulsionamento / Mídia</option>
                <option value="Outros">Outros</option>
            </select>
        </div>

        <div class="campo">
            <label for="f-ini">Data Inicial</label>
            <input type="date" id="f-ini">
        </div>

        <div class="campo">
            <label for="f-fim">Data Final</label>
            <input type="date" id="f-fim">
        </div>

        <div>
            <button type="button" class="btn btn-cancelar" id="btn-limpar-filtros">Limpar Filtros</button>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th style="width:95px;">Data</th>
                <th style="width:110px;">Nível</th>
                <th>Favorecido / Hierarquia</th>
                <th>Destinação</th>
                <th style="width:100px;">Forma</th>
                <th class="num" style="width:120px;">Valor</th>
                <?php if ($__podeEditar): ?>
                <th style="width:140px;">Ações</th>
                <?php endif; ?>
            </tr>
        </thead>
        <tbody id="tbody-pagamentos">
            <tr><td colspan="7" style="text-align:center;color:#999;padding:20px;">Carregando pagamentos...</td></tr>
        </tbody>
    </table>
</div>

<script>
(function () {
    const PODE_EDITAR = <?= $__podeEditar ? 'true' : 'false' ?>;

    let coordenadores = [];
    let liderancas    = [];
    let membros       = [];
    let pagamentos    = [];

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, m => ({
            '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'
        }[m]));
    }

    function fmtBRL(v) {
        return Number(v || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
    }

    function fmtDataBR(iso) {
        if (!iso) return '—';
        const p = iso.split('-');
        return p.length === 3 ? `${p[2]}/${p[1]}/${p[0]}` : iso;
    }

    async function apiGet(url) {
        const resp = await fetch(url);
        const data = await resp.json();
        if (!resp.ok || !data.ok) throw new Error(data.msg || 'Erro ao carregar dados');
        return data;
    }

    async function apiPost(url, fd) {
        const resp = await fetch(url, { method: 'POST', body: fd });
        const data = await resp.json();
        if (!resp.ok || !data.ok) throw new Error(data.msg || 'Erro ao salvar');
        return data;
    }

    function atualizarCascataForm(preLider = '', preMembro = '') {
        const tipo    = document.getElementById('p-tipo').value;
        const coordId = Number(document.getElementById('p-coord').value || 0);
        const selLider  = document.getElementById('p-lider');
        const selMembro = document.getElementById('p-membro');

        if (tipo === 'coordenador') {
            selLider.innerHTML = '<option value="">— Não aplicável —</option>';
            selLider.disabled = true;
            selLider.required = false;

            selMembro.innerHTML = '<option value="">— Não aplicável —</option>';
            selMembro.disabled = true;
            selMembro.required = false;
            return;
        }

        selLider.disabled = false;
        selLider.required = true;
        const lidsFiltradas = liderancas.filter(l => Number(l.coordenador_id) === coordId);
        let optL = '<option value="">Selecione a liderança...</option>';
        lidsFiltradas.forEach(l => {
            optL += `<option value="${l.id}">${esc(l.nome)}</option>`;
        });
        selLider.innerHTML = optL;
        if (preLider) selLider.value = String(preLider);

        if (tipo === 'lideranca') {
            selMembro.innerHTML = '<option value="">— Não aplicável —</option>';
            selMembro.disabled = true;
            selMembro.required = false;
            return;
        }

        const liderId = Number(selLider.value || 0);
        selMembro.disabled = false;
        selMembro.required = true;
        const memsFiltrados = membros.filter(m => Number(m.lider_id) === liderId);
        let optM = '<option value="">Selecione o membro...</option>';
        memsFiltrados.forEach(m => {
            const ap = m.apelido ? ` (${m.apelido})` : '';
            optM += `<option value="${m.id}">${esc(m.nome + ap)}</option>`;
        });
        selMembro.innerHTML = optM;
        if (preMembro) selMembro.value = String(preMembro);
    }

    function popularSelectsBase() {
        const selCoordForm   = document.getElementById('p-coord');
        const selCoordFiltro = document.getElementById('f-coord');
        const valCoordForm   = selCoordForm ? selCoordForm.value : '';
        const valCoordFiltro = selCoordFiltro.value;

        let optCForm   = '<option value="">Selecione o coordenador...</option>';
        let optCFiltro = '<option value="0">Todos os coordenadores</option>';

        coordenadores.forEach(c => {
            const label = `${c.nome} (${c.ano_campanha} · Nº ${c.numero_candidato})`;
            optCForm   += `<option value="${c.id}">${esc(label)}</option>`;
            optCFiltro += `<option value="${c.id}">${esc(label)}</option>`;
        });

        if (selCoordForm) {
            selCoordForm.innerHTML = optCForm;
            if (valCoordForm) selCoordForm.value = valCoordForm;
        }
        selCoordFiltro.innerHTML = optCFiltro;
        if (valCoordFiltro) selCoordFiltro.value = valCoordFiltro;

        const selLiderFiltro = document.getElementById('f-lider');
        const valLiderFiltro = selLiderFiltro.value;
        const cidFiltro      = Number(selCoordFiltro.value || 0);

        let optLFiltro = '<option value="0">Todas as lideranças</option>';
        liderancas
            .filter(l => cidFiltro === 0 || Number(l.coordenador_id) === cidFiltro)
            .forEach(l => {
                optLFiltro += `<option value="${l.id}">${esc(l.nome)}</option>`;
            });
        selLiderFiltro.innerHTML = optLFiltro;
        if (valLiderFiltro) selLiderFiltro.value = valLiderFiltro;
    }

    async function carregarDados() {
        try {
            const qs = new URLSearchParams({
                ajax: 'carregar',
                tipo: document.getElementById('f-tipo').value,
                coordenador_id: document.getElementById('f-coord').value,
                lider_id: document.getElementById('f-lider').value,
                destinacao: document.getElementById('f-destinacao').value,
                data_ini: document.getElementById('f-ini').value,
                data_fim: document.getElementById('f-fim').value,
            });

            const data = await apiGet('pagamentos_equipe.php?' + qs.toString());
            coordenadores = data.coordenadores || [];
            liderancas    = data.liderancas || [];
            membros       = data.membros || [];
            pagamentos    = data.pagamentos || [];

            popularSelectsBase();
            if (PODE_EDITAR) atualizarCascataForm(
                document.getElementById('p-lider').value,
                document.getElementById('p-membro').value
            );

            const k = data.kpis || {};
            const tot = Number(k.total_geral || 0);
            const tc  = Number(k.total_coordenador || 0);
            const tl  = Number(k.total_lideranca || 0);
            const tm  = Number(k.total_membro || 0);

            document.getElementById('kpi-total').textContent      = fmtBRL(tot);
            document.getElementById('kpi-qtd').textContent        = `${k.qtd_lancamentos || 0} lançamento(s)`;
            document.getElementById('kpi-coord').textContent      = fmtBRL(tc);
            document.getElementById('kpi-coord-pct').textContent  = tot > 0 ? ((tc / tot) * 100).toFixed(1) + '% do total' : '0% do total';
            document.getElementById('kpi-lider').textContent      = fmtBRL(tl);
            document.getElementById('kpi-lider-pct').textContent  = tot > 0 ? ((tl / tot) * 100).toFixed(1) + '% do total' : '0% do total';
            document.getElementById('kpi-membro').textContent     = fmtBRL(tm);
            document.getElementById('kpi-membro-pct').textContent = tot > 0 ? ((tm / tot) * 100).toFixed(1) + '% do total' : '0% do total';

            renderTabela();
        } catch (err) {
            document.getElementById('tbody-pagamentos').innerHTML =
                `<tr><td colspan="7" style="text-align:center;color:#dc3545;padding:20px;">✘ ${esc(err.message)}</td></tr>`;
        }
    }

    function renderTabela() {
        const tbody = document.getElementById('tbody-pagamentos');
        if (!pagamentos.length) {
            tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;color:#999;padding:20px;">Nenhum pagamento encontrado para os filtros selecionados.</td></tr>';
            return;
        }

        let html = '';
        pagamentos.forEach(p => {
            let badgeNivel = '';
            let favorecidoHtml = '';

            if (p.tipo_favorecido === 'coordenador') {
                badgeNivel = '<span class="badge badge-coord">Coordenador</span>';
                favorecidoHtml = `<strong>${esc(p.coordenador_nome || '—')}</strong>`;
            } else if (p.tipo_favorecido === 'lideranca') {
                badgeNivel = '<span class="badge badge-lider">Liderança</span>';
                favorecidoHtml = `<strong>${esc(p.lider_nome || '—')}</strong>`
                               + `<div style="font-size:11.5px;color:#666;">Coord.: ${esc(p.coordenador_nome || '—')}</div>`;
            } else {
                badgeNivel = '<span class="badge badge-membro">Membro</span>';
                const ap = p.membro_apelido ? ` (${p.membro_apelido})` : '';
                favorecidoHtml = `<strong>${esc((p.membro_nome || '—') + ap)}</strong>`
                               + `<div style="font-size:11.5px;color:#666;">Líd.: ${esc(p.lider_nome || '—')} · Coord.: ${esc(p.coordenador_nome || '—')}</div>`;
            }

            html += `<tr>
                <td><strong>${fmtDataBR(p.data_pagamento)}</strong></td>
                <td>${badgeNivel}</td>
                <td>${favorecidoHtml}</td>
                <td>
                    <span class="badge badge-dest">${esc(p.destinacao)}</span>
                    ${p.comprovante_ref ? `<div style="font-size:11px;color:#555;margin-top:3px;">Ref.: ${esc(p.comprovante_ref)}</div>` : ''}
                    ${p.observacoes ? `<div style="font-size:11.5px;color:#666;margin-top:2px;">${esc(p.observacoes)}</div>` : ''}
                </td>
                <td>${esc(p.forma_pagamento || '—')}</td>
                <td class="num"><strong style="color:#0f766e;">${fmtBRL(p.valor)}</strong></td>
                ${PODE_EDITAR ? `<td>
                    <div style="display:flex;gap:5px;">
                        <button type="button" class="btn btn-editar" data-acao="editar" data-id="${p.id}">Editar</button>
                        <button type="button" class="btn btn-excluir" data-acao="excluir" data-id="${p.id}">Excluir</button>
                    </div>
                </td>` : ''}
            </tr>`;
        });
        tbody.innerHTML = html;
    }

    if (PODE_EDITAR) {
        document.getElementById('p-tipo').addEventListener('change', () => atualizarCascataForm());
        document.getElementById('p-coord').addEventListener('change', () => atualizarCascataForm());
        document.getElementById('p-lider').addEventListener('change', () => {
            atualizarCascataForm(document.getElementById('p-lider').value);
        });

        document.getElementById('p-valor').addEventListener('input', function () {
            let v = this.value.replace(/\D/g, '');
            if (!v) { this.value = ''; return; }
            v = (Number(v) / 100).toFixed(2).replace('.', ',');
            v = v.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            this.value = v;
        });

        function resetarForm() {
            document.getElementById('p-id').value = '0';
            document.getElementById('form-pagamento').reset();
            document.getElementById('p-data').value = '<?= date('Y-m-d') ?>';
            document.getElementById('titulo-form').textContent = '+ Registrar Novo Pagamento';
            document.getElementById('btn-salvar').textContent = 'Salvar Pagamento';
            document.getElementById('btn-cancelar-edicao').style.display = 'none';
            atualizarCascataForm();
        }

        document.getElementById('btn-cancelar-edicao').addEventListener('click', () => {
            resetarForm();
            document.getElementById('msg-form').textContent = '';
        });

        document.getElementById('form-pagamento').addEventListener('submit', async function (e) {
            e.preventDefault();
            const msgEl = document.getElementById('msg-form');
            const btn   = document.getElementById('btn-salvar');

            const fd = new FormData();
            fd.append('id', document.getElementById('p-id').value);
            fd.append('tipo_favorecido', document.getElementById('p-tipo').value);
            fd.append('coordenador_id', document.getElementById('p-coord').value);
            fd.append('lider_id', document.getElementById('p-lider').value);
            fd.append('membro_id', document.getElementById('p-membro').value);
            fd.append('data_pagamento', document.getElementById('p-data').value);
            fd.append('valor', document.getElementById('p-valor').value);
            fd.append('destinacao', document.getElementById('p-destinacao').value);
            fd.append('forma_pagamento', document.getElementById('p-forma').value);
            fd.append('comprovante_ref', document.getElementById('p-comprovante').value);
            fd.append('observacoes', document.getElementById('p-obs').value);

            btn.disabled = true;
            msgEl.textContent = 'Salvando...';
            msgEl.style.color = '#666';

            try {
                const res = await apiPost('pagamentos_equipe.php?ajax=salvar', fd);
                resetarForm();
                msgEl.textContent = '✔ ' + res.msg;
                msgEl.style.color = '#28a745';
                await carregarDados();
            } catch (err) {
                msgEl.textContent = '✘ ' + err.message;
                msgEl.style.color = '#dc3545';
            } finally {
                btn.disabled = false;
            }
        });

        document.getElementById('tbody-pagamentos').addEventListener('click', async function (e) {
            const btn = e.target.closest('button[data-acao]');
            if (!btn) return;

            const acao = btn.getAttribute('data-acao');
            const id   = Number(btn.getAttribute('data-id'));
            const item = pagamentos.find(x => Number(x.id) === id);
            if (!item) return;

            if (acao === 'editar') {
                document.getElementById('p-id').value = item.id;
                document.getElementById('p-tipo').value = item.tipo_favorecido;
                document.getElementById('p-coord').value = item.coordenador_id;
                atualizarCascataForm(item.lider_id || '', item.membro_id || '');

                document.getElementById('p-data').value = item.data_pagamento;
                document.getElementById('p-valor').value = Number(item.valor).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                document.getElementById('p-destinacao').value = item.destinacao;
                document.getElementById('p-forma').value = item.forma_pagamento || 'PIX';
                document.getElementById('p-comprovante').value = item.comprovante_ref || '';
                document.getElementById('p-obs').value = item.observacoes || '';

                document.getElementById('titulo-form').textContent = '✏️ Editando Lançamento #' + item.id;
                document.getElementById('btn-salvar').textContent = 'Salvar Alterações';
                document.getElementById('btn-cancelar-edicao').style.display = 'inline-block';
                document.getElementById('msg-form').textContent = '';
                window.scrollTo({ top: 0, behavior: 'smooth' });
            }

            if (acao === 'excluir') {
                if (!confirm(`Excluir o pagamento de ${fmtBRL(item.valor)} (${item.destinacao})?`)) return;
                try {
                    const fd = new FormData();
                    fd.append('id', String(id));
                    await apiPost('pagamentos_equipe.php?ajax=excluir', fd);
                    await carregarDados();
                } catch (err) {
                    alert('Erro: ' + err.message);
                }
            }
        });
    }

    ['f-tipo', 'f-coord', 'f-lider', 'f-destinacao', 'f-ini', 'f-fim'].forEach(id => {
        document.getElementById(id).addEventListener('change', () => {
            if (id === 'f-coord') {
                document.getElementById('f-lider').value = '0';
            }
            carregarDados();
        });
    });

    document.getElementById('btn-limpar-filtros').addEventListener('click', () => {
        document.getElementById('f-tipo').value = '';
        document.getElementById('f-coord').value = '0';
        document.getElementById('f-lider').value = '0';
        document.getElementById('f-destinacao').value = '';
        document.getElementById('f-ini').value = '';
        document.getElementById('f-fim').value = '';
        carregarDados();
    });

    carregarDados();
})();
</script>

<?php endif; ?>
</body>
</html>