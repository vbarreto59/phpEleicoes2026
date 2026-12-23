<?php
// ------------------------------------------------------------
// gerar_dados_teste.php
// Gera e remove massa de dados fictícia para testar Equipes
// Vinculado por padrão ao candidato 22022
// Utiliza o campo `origem` = 'teste' em todas as tabelas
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

$TAG_TESTE = '[TESTE]';
$msg = '';
$tipoMsg = '';

// Verifica se a estrutura de equipes e a coluna `origem` já existem
$temTabEquipes = (bool)$pdo->query("SHOW TABLES LIKE 'lideranca_equipes'")->fetchColumn();
$temColEquipe  = false;
$temColOrigem  = false;

if ($temTabEquipes) {
    foreach ($pdo->query("SHOW COLUMNS FROM lideranca_membros") as $c) {
        if ($c['Field'] === 'equipe_id') { $temColEquipe = true; }
        if ($c['Field'] === 'origem')    { $temColOrigem = true; }
    }
}

// ============================================================
// FUNÇÕES AUXILIARES PARA DADOS ALEATÓRIOS
// ============================================================
function gerarNomeAleatorio(): string {
    static $nomes = [
        'Carlos', 'João', 'Maria', 'Ana', 'Pedro', 'Lucas', 'Marcos', 'Paulo',
        'Fernanda', 'Juliana', 'Roberto', 'Ricardo', 'Rafael', 'Camila', 'Patrícia',
        'Eduardo', 'Bruno', 'Felipe', 'Gustavo', 'Amanda', 'Luciana', 'Marcelo',
        'André', 'Thiago', 'Vanessa', 'Beatriz', 'Rodrigo', 'Diego', 'Daniel', 'Renata'
    ];
    static $sobrenomes = [
        'Silva', 'Santos', 'Oliveira', 'Souza', 'Lima', 'Pereira', 'Costa', 'Ferreira',
        'Rodrigues', 'Almeida', 'Nascimento', 'Araújo', 'Melo', 'Barbosa', 'Ribeiro',
        'Martins', 'Carvalho', 'Gomes', 'Rocha', 'Dias', 'Mendes', 'Freitas', 'Cavalcanti'
    ];
    return $nomes[array_rand($nomes)] . ' ' . $sobrenomes[array_rand($sobrenomes)] . ' ' . $sobrenomes[array_rand($sobrenomes)];
}

function gerarTelefone(): string {
    return '(81) 9' . rand(8000, 9999) . '-' . rand(1000, 9999);
}

function gerarBairro(): string {
    static $bairros = ['Boa Viagem', 'Setúbal', 'Pina', 'Imbiribeira', 'Espinheiro', 'Rosarinho', 'Graças', 'Torre', 'Afogados', 'Várzea', 'Casa Amarela', 'Ibura'];
    return $bairros[array_rand($bairros)];
}

function gerarCpfFicticio(int &$seq): string {
    // Formato único 999.XXX.XXX-XX para não colidir com uk_cpf
    $seq++;
    $base = str_pad((string)$seq, 6, '0', STR_PAD_LEFT);
    $d1 = rand(10, 99);
    return '999.' . substr($base, 0, 3) . '.' . substr($base, 3, 3) . '-' . $d1;
}

// ============================================================
// DADOS PADRÃO DO CANDIDATO 22022
// ============================================================
$numPadrao  = 22022;
$anoPadrao  = 2026;
$nomePadrao = 'CANDIDATO 22022';

try {
    $stCand = $pdo->prepare("
        SELECT ano, nomeCandidatoResp
          FROM votos
         WHERE numero = :num AND nomeCandidatoResp <> ''
         ORDER BY ano DESC
         LIMIT 1
    ");
    $stCand->execute([':num' => $numPadrao]);
    if ($rowCand = $stCand->fetch()) {
        $anoPadrao  = (int)$rowCand['ano'];
        $nomePadrao = $rowCand['nomeCandidatoResp'];
    }
} catch (Exception $e) {
    // mantém os valores padrão
}

// ============================================================
// AÇÕES POST (GERAR / REMOVER)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $temTabEquipes && $temColEquipe && $temColOrigem) {
    $acao = $_POST['acao'] ?? '';

    if ($acao === 'gerar') {
        $anoCampanha     = (int)($_POST['ano_campanha'] ?? $anoPadrao);
        $numeroCandidato = (int)($_POST['numero_candidato'] ?? $numPadrao);
        $nomeCandidato   = trim($_POST['nome_candidato'] ?? '');

        if ($numeroCandidato <= 0) {
            $numeroCandidato = 22022;
        }
        if ($nomeCandidato === '') {
            try {
                $stCand = $pdo->prepare("
                    SELECT nomeCandidatoResp
                      FROM votos
                     WHERE numero = :num AND nomeCandidatoResp <> ''
                     ORDER BY ano DESC
                     LIMIT 1
                ");
                $stCand->execute([':num' => $numeroCandidato]);
                $nomeCandidato = (string)($stCand->fetchColumn() ?: 'CANDIDATO 22022');
            } catch (Exception $e) {
                $nomeCandidato = 'CANDIDATO 22022';
            }
        }

        try {
            $pdo->beginTransaction();

            $lote = date('His');
            $seqCpf = rand(100000, 899999);

            $stmtCoord = $pdo->prepare("
                INSERT INTO coordenadores
                    (numero_candidato, ano_campanha, expectativa_votos, nomeCandidatoResp, nome, cpf, telefone, email, observacoes, origem, ativo)
                VALUES
                    (:num, :ano, :exp, :cand, :nome, :cpf, :tel, :email, :obs, 'teste', 1)
            ");

            $stmtLider = $pdo->prepare("
                INSERT INTO liderancas
                    (coordenador_id, nome, cpf, telefone, email, observacoes, expectativa_votos, origem, ativo)
                VALUES
                    (:cid, :nome, :cpf, :tel, :email, :obs, :exp, 'teste', 1)
            ");

            $stmtEquipe = $pdo->prepare("
                INSERT INTO lideranca_equipes
                    (lider_id, nome, responsavel_membro_id, descricao, origem, ativo)
                VALUES
                    (:lid, :nome, NULL, :desc, 'teste', 1)
            ");

            $stmtMembro = $pdo->prepare("
                INSERT INTO lideranca_membros
                    (lider_id, equipe_id, nome, apelido, comunidade_bairro, telefone, expectativa_votos, observacoes, origem, ativo)
                VALUES
                    (:lid, :eid, :nome, :apelido, :bairro, :tel, :exp, :obs, 'teste', 1)
            ");

            $stmtUpdResp = $pdo->prepare("
                UPDATE lideranca_equipes SET responsavel_membro_id = :mid WHERE id = :eid
            ");

            $letrasEquipe = ['A', 'B'];
            $qtdCoords = 0; $qtdLideres = 0; $qtdEquipes = 0; $qtdMembros = 0;

            for ($c = 1; $c <= 2; $c++) {
                $nomeCoord = $TAG_TESTE . " Coordenador $c - " . gerarNomeAleatorio();
                $stmtCoord->execute([
                    ':num'   => $numeroCandidato,
                    ':ano'   => $anoCampanha,
                    ':exp'   => 200,
                    ':cand'  => $nomeCandidato,
                    ':nome'  => $nomeCoord,
                    ':cpf'   => gerarCpfFicticio($seqCpf),
                    ':tel'   => gerarTelefone(),
                    ':email' => "coord{$c}_{$lote}@teste.local",
                    ':obs'   => "$TAG_TESTE Registro gerado automaticamente para teste (Cand. {$numeroCandidato}) em " . date('d/m/Y H:i:s'),
                ]);
                $coordId = (int)$pdo->lastInsertId();
                $qtdCoords++;

                for ($l = 1; $l <= 2; $l++) {
                    $nomeLider = $TAG_TESTE . " Liderança {$c}.{$l} - " . gerarNomeAleatorio();
                    $stmtLider->execute([
                        ':cid'   => $coordId,
                        ':nome'  => $nomeLider,
                        ':cpf'   => gerarCpfFicticio($seqCpf),
                        ':tel'   => gerarTelefone(),
                        ':email' => "lider{$c}_{$l}_{$lote}@teste.local",
                        ':obs'   => "$TAG_TESTE Registro gerado automaticamente para teste (Cand. {$numeroCandidato}) em " . date('d/m/Y H:i:s'),
                        ':exp'   => 100,
                    ]);
                    $liderId = (int)$pdo->lastInsertId();
                    $qtdLideres++;

                    for ($e = 0; $e < 2; $e++) {
                        $letra = $letrasEquipe[$e];
                        $nomeEquipe = "Equipe $letra $TAG_TESTE";
                        $stmtEquipe->execute([
                            ':lid'  => $liderId,
                            ':nome' => $nomeEquipe,
                            ':desc' => "$TAG_TESTE Equipe de teste vinculada à Liderança {$c}.{$l}",
                        ]);
                        $equipeId = (int)$pdo->lastInsertId();
                        $qtdEquipes++;

                        $primeiroMembroId = 0;
                        for ($m = 1; $m <= 10; $m++) {
                            $nomeBase = gerarNomeAleatorio();
                            $nomeMembro = $TAG_TESTE . " " . $nomeBase;
                            $expVotos = rand(2, 10);
                            $stmtMembro->execute([
                                ':lid'     => $liderId,
                                ':eid'     => $equipeId,
                                ':nome'    => $nomeMembro,
                                ':apelido' => "Teste M{$m}",
                                ':bairro'  => gerarBairro(),
                                ':tel'     => gerarTelefone(),
                                ':exp'     => $expVotos,
                                ':obs'     => "$TAG_TESTE Membro fictício gerado em " . date('d/m/Y H:i:s'),
                            ]);
                            $membroId = (int)$pdo->lastInsertId();
                            if ($m === 1) {
                                $primeiroMembroId = $membroId;
                            }
                            $qtdMembros++;
                        }

                        // Define o 1º membro da equipe como responsável
                        if ($primeiroMembroId > 0) {
                            $stmtUpdResp->execute([':mid' => $primeiroMembroId, ':eid' => $equipeId]);
                        }
                    }
                }
            }

            $pdo->commit();
            $msg = "Dados de teste gerados com <code>origem = 'teste'</code> para o candidato <b>{$numeroCandidato} — " . htmlspecialchars($nomeCandidato) . " ({$anoCampanha})</b>: <b>$qtdCoords coordenadores</b>, <b>$qtdLideres lideranças</b>, <b>$qtdEquipes equipes</b> e <b>$qtdMembros membros</b>.";
            $tipoMsg = 'sucesso';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $msg = 'Erro ao gerar dados de teste: ' . $e->getMessage();
            $tipoMsg = 'erro';
        }
    }

    if ($acao === 'remover') {
        try {
            $pdo->beginTransaction();

            // 1. Remove membros marcados com origem = 'teste'
            $delM = $pdo->exec("DELETE FROM lideranca_membros WHERE origem = 'teste'");

            // 2. Remove equipes marcadas com origem = 'teste'
            $delE = $pdo->exec("DELETE FROM lideranca_equipes WHERE origem = 'teste'");

            // 3. Remove lideranças marcadas com origem = 'teste'
            $delL = $pdo->exec("DELETE FROM liderancas WHERE origem = 'teste'");

            // 4. Remove coordenadores marcados com origem = 'teste'
            $delC = $pdo->exec("DELETE FROM coordenadores WHERE origem = 'teste'");

            $pdo->commit();
            $msg = "Registros com <code>origem = 'teste'</code> removidos: <b>$delC coordenadores</b>, <b>$delL lideranças</b>, <b>$delE equipes</b> e <b>$delM membros</b>.";
            $tipoMsg = 'aviso';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $msg = 'Erro ao remover dados de teste: ' . $e->getMessage();
            $tipoMsg = 'erro';
        }
    }
}

// ============================================================
// CONTAGEM ATUAL DOS REGISTROS DE TESTE (origem = 'teste')
// ============================================================
$contagem = ['coords' => 0, 'lideres' => 0, 'equipes' => 0, 'membros' => 0];
if ($temTabEquipes && $temColEquipe && $temColOrigem) {
    $contagem['coords']  = (int)$pdo->query("SELECT COUNT(*) FROM coordenadores WHERE origem = 'teste'")->fetchColumn();
    $contagem['lideres'] = (int)$pdo->query("SELECT COUNT(*) FROM liderancas WHERE origem = 'teste'")->fetchColumn();
    $contagem['equipes'] = (int)$pdo->query("SELECT COUNT(*) FROM lideranca_equipes WHERE origem = 'teste'")->fetchColumn();
    $contagem['membros'] = (int)$pdo->query("SELECT COUNT(*) FROM lideranca_membros WHERE origem = 'teste'")->fetchColumn();
}
$totalTestes = array_sum($contagem);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<title>Gerar Dados de Teste — Equipes</title>
<style>
    body { font-family: Arial, sans-serif; margin: 20px; background: #f7f7f7; color: #333; }
    .container { max-width: 820px; margin: 0 auto; }
    .link-voltar { display: inline-block; margin-bottom: 15px; margin-right: 15px; color: #0069d9; text-decoration: none; font-size: 14px; }
    .link-voltar:hover { text-decoration: underline; }
    .card { background: #fff; border-radius: 8px; padding: 20px 24px; box-shadow: 0 1px 4px rgba(0,0,0,.1); margin-bottom: 20px; }
    h1 { margin-top: 0; font-size: 22px; color: #333; }
    .kpis { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin: 18px 0; }
    .kpi { background: #f4f8fc; border-left: 4px solid #0069d9; padding: 12px 14px; border-radius: 6px; }
    .kpi .rotulo { font-size: 11px; text-transform: uppercase; color: #666; }
    .kpi .valor { font-size: 24px; font-weight: bold; color: #0069d9; margin-top: 3px; }
    .msg { padding: 12px 16px; border-radius: 6px; margin-bottom: 16px; font-size: 14px; }
    .msg.sucesso { background: #d4f5dd; color: #1c7a34; border-left: 5px solid #28a745; }
    .msg.aviso   { background: #fff3cd; color: #856404; border-left: 5px solid #ffc107; }
    .msg.erro    { background: #fdecea; color: #a71d2a; border-left: 5px solid #dc3545; }
    .grid-form { display: grid; grid-template-columns: 1fr 1fr 2fr; gap: 12px; margin-bottom: 16px; }
    .campo label { display: block; font-size: 12px; font-weight: bold; margin-bottom: 4px; color: #555; }
    .campo input { width: 100%; padding: 8px 10px; border: 1px solid #ccc; border-radius: 4px; box-sizing: border-box; font-size: 14px; }
    .acoes { display: flex; gap: 12px; flex-wrap: wrap; align-items: center; }
    .btn { padding: 10px 18px; border: none; border-radius: 5px; font-size: 14px; font-weight: bold; cursor: pointer; }
    .btn-gerar { background: #28a745; color: #fff; }
    .btn-gerar:hover { background: #1e7e34; }
    .btn-remover { background: #dc3545; color: #fff; }
    .btn-remover:hover { background: #b02a37; }
    .btn-remover:disabled { background: #ccc; cursor: not-allowed; }
    .nota { font-size: 12.5px; color: #666; line-height: 1.5; margin-top: 10px; }
</style>
</head>
<body>
<div class="container">

    <a href="organograma_drag.php" class="link-voltar">&larr; Ir para Organograma</a>
    <a href="gerenciar_equipes.php" class="link-voltar">🧩 Gerenciar Equipes</a>
    <a href="cadastrar_liderancas.php" class="link-voltar">📋 Ir para Lideranças</a>
    <a href="index_card.php" class="link-voltar">🏠 Menu principal</a>

    <div class="card">
        <h1>🧪 Gerador de Dados de Teste (Equipes)</h1>

        <?php if (!$temTabEquipes || !$temColEquipe || !$temColOrigem): ?>
            <div class="msg erro">
                ⚠️ A tabela <code>lideranca_equipes</code>, a coluna <code>equipe_id</code> ou a coluna <code>origem</code> ainda não existe. Rode o SQL antes de gerar os dados.
            </div>
        <?php else: ?>

            <?php if ($msg !== ''): ?>
                <div class="msg <?= htmlspecialchars($tipoMsg) ?>"><?= $msg ?></div>
            <?php endif; ?>

            <p style="font-size:14px;color:#555;">
                Registros com <code>origem = 'teste'</code> atualmente no banco de dados:
            </p>

            <div class="kpis">
                <div class="kpi">
                    <div class="rotulo">Coordenadores</div>
                    <div class="valor"><?= $contagem['coords'] ?></div>
                </div>
                <div class="kpi">
                    <div class="rotulo">Lideranças</div>
                    <div class="valor"><?= $contagem['lideres'] ?></div>
                </div>
                <div class="kpi">
                    <div class="rotulo">Equipes</div>
                    <div class="valor"><?= $contagem['equipes'] ?></div>
                </div>
                <div class="kpi">
                    <div class="rotulo">Membros</div>
                    <div class="valor"><?= $contagem['membros'] ?></div>
                </div>
            </div>

            <form method="post" style="margin-bottom:14px;">
                <input type="hidden" name="acao" value="gerar">
                <div class="grid-form">
                    <div class="campo">
                        <label for="ano_campanha">Ano da Campanha</label>
                        <input type="number" name="ano_campanha" id="ano_campanha" value="<?= (int)$anoPadrao ?>" min="2000" max="2035">
                    </div>
                    <div class="campo">
                        <label for="numero_candidato">Nº Candidato</label>
                        <input type="number" name="numero_candidato" id="numero_candidato" value="<?= (int)$numPadrao ?>">
                    </div>
                    <div class="campo">
                        <label for="nome_candidato">Nome do Candidato</label>
                        <input type="text" name="nome_candidato" id="nome_candidato" value="<?= htmlspecialchars($nomePadrao) ?>">
                    </div>
                </div>

                <div class="acoes">
                    <button type="submit" class="btn btn-gerar">
                        ➕ Gerar 2 Coord. / 4 Lider. / 8 Equipes / 80 Membros
                    </button>
                </div>
            </form>

            <form method="post" onsubmit="return confirm('Tem certeza que deseja REMOVER TODOS os registros com origem = \'teste\'?');">
                <input type="hidden" name="acao" value="remover">
                <button type="submit" class="btn btn-remover" <?= $totalTestes === 0 ? 'disabled' : '' ?>>
                    🗑️ Remover Todos os Dados de Teste (<?= $totalTestes ?> registros)
                </button>
            </form>

            <p class="nota">
- Os registros são vinculados ao candidato <strong>22022</strong> (ano e nome carregados automaticamente da tabela <code>votos</code>).<br>
- Todos os registros gerados recebem <strong><code>origem = 'teste'</code></strong> e o prefixo <strong>[TESTE]</strong> para identificação fácil e exclusão segura.<br>
- O 1º membro gerado em cada equipe já é definido automaticamente como o <strong>responsável</strong> pela equipe.<br>
- O botão de remoção apaga <strong>apenas</strong> os registros com <code>origem = 'teste'</code>, preservando os seus cadastros reais (<code>origem = 'cadastro'</code>).
            </p>

        <?php endif; ?>
    </div>

</div>
</body>
</html>