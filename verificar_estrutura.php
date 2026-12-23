<?php
// ------------------------------------------------------------
// verificar_estrutura.php — Compara a estrutura esperada x banco atual
// Suba no servidor remoto e acesse para ver tabelas/campos faltantes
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
// ESTRUTURA ESPERADA (baseada no sistema local atual)
// ============================================================
$estruturaEsperada = [
    'coordenadores' => [
        'descricao' => 'Coordenadores de campanha',
        'obrigatoria' => true,
        'colunas' => [
            'id'                => ['tipo' => 'INT NOT NULL AUTO_INCREMENT', 'obs' => 'Chave primária'],
            'nome'              => ['tipo' => 'VARCHAR(150) NOT NULL', 'obs' => 'Nome do coordenador'],
            'telefone'          => ['tipo' => 'VARCHAR(30) NULL', 'obs' => 'Contato'],
            'email'             => ['tipo' => 'VARCHAR(150) NULL', 'obs' => 'E-mail (opcional)'],
            'numero_candidato'  => ['tipo' => 'INT NULL', 'obs' => 'Número do candidato vinculado'],
            'ano_campanha'      => ['tipo' => 'INT NULL', 'obs' => 'Ano da campanha (ex: 2026)'],
            'expectativa_votos' => ['tipo' => 'INT NOT NULL DEFAULT 0', 'obs' => 'Meta de votos'],
            'ativo'             => ['tipo' => 'TINYINT(1) NOT NULL DEFAULT 1', 'obs' => '1=Ativo, 0=Inativo'],
            'origem'            => ['tipo' => "VARCHAR(20) NOT NULL DEFAULT 'cadastro'", 'obs' => 'cadastro ou teste'],
        ],
        'create_sql' => "CREATE TABLE `coordenadores` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `nome` VARCHAR(150) NOT NULL,
  `telefone` VARCHAR(30) NULL,
  `email` VARCHAR(150) NULL,
  `numero_candidato` INT NULL,
  `ano_campanha` INT NULL,
  `expectativa_votos` INT NOT NULL DEFAULT 0,
  `ativo` TINYINT(1) NOT NULL DEFAULT 1,
  `origem` VARCHAR(20) NOT NULL DEFAULT 'cadastro',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
    ],

    'liderancas' => [
        'descricao' => 'Lideranças vinculadas aos coordenadores',
        'obrigatoria' => true,
        'colunas' => [
            'id'                => ['tipo' => 'INT NOT NULL AUTO_INCREMENT', 'obs' => 'Chave primária'],
            'coordenador_id'    => ['tipo' => 'INT NOT NULL', 'obs' => 'FK para coordenadores.id'],
            'nome'              => ['tipo' => 'VARCHAR(150) NOT NULL', 'obs' => 'Nome da liderança'],
            'telefone'          => ['tipo' => 'VARCHAR(30) NULL', 'obs' => 'Contato'],
            'expectativa_votos' => ['tipo' => 'INT NOT NULL DEFAULT 0', 'obs' => 'Meta de votos'],
            'ativo'             => ['tipo' => 'TINYINT(1) NOT NULL DEFAULT 1', 'obs' => '1=Ativo, 0=Inativo'],
            'origem'            => ['tipo' => "VARCHAR(20) NOT NULL DEFAULT 'cadastro'", 'obs' => 'cadastro ou teste'],
        ],
        'create_sql' => "CREATE TABLE `liderancas` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `coordenador_id` INT NOT NULL,
  `nome` VARCHAR(150) NOT NULL,
  `telefone` VARCHAR(30) NULL,
  `expectativa_votos` INT NOT NULL DEFAULT 0,
  `ativo` TINYINT(1) NOT NULL DEFAULT 1,
  `origem` VARCHAR(20) NOT NULL DEFAULT 'cadastro',
  PRIMARY KEY (`id`),
  KEY `idx_lider_coord` (`coordenador_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
    ],

    'lideranca_equipes' => [
        'descricao' => 'Equipes vinculadas às lideranças',
        'obrigatoria' => true,
        'colunas' => [
            'id'                    => ['tipo' => 'INT NOT NULL AUTO_INCREMENT', 'obs' => 'Chave primária'],
            'lider_id'              => ['tipo' => 'INT NOT NULL', 'obs' => 'FK para liderancas.id'],
            'nome'                  => ['tipo' => 'VARCHAR(150) NOT NULL', 'obs' => 'Nome da equipe'],
            'descricao'             => ['tipo' => 'TEXT NULL', 'obs' => 'Descrição opcional'],
            'responsavel_membro_id' => ['tipo' => 'INT NULL', 'obs' => 'FK para lideranca_membros.id'],
            'ativo'                 => ['tipo' => 'TINYINT(1) NOT NULL DEFAULT 1', 'obs' => '1=Ativa, 0=Inativa'],
            'origem'                => ['tipo' => "VARCHAR(20) NOT NULL DEFAULT 'cadastro'", 'obs' => 'cadastro ou teste'],
        ],
        'create_sql' => "CREATE TABLE `lideranca_equipes` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `lider_id` INT NOT NULL,
  `nome` VARCHAR(150) NOT NULL,
  `descricao` TEXT NULL,
  `responsavel_membro_id` INT NULL,
  `ativo` TINYINT(1) NOT NULL DEFAULT 1,
  `origem` VARCHAR(20) NOT NULL DEFAULT 'cadastro',
  PRIMARY KEY (`id`),
  KEY `idx_equipe_lider` (`lider_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
    ],

    'lideranca_membros' => [
        'descricao' => 'Membros das lideranças e equipes',
        'obrigatoria' => true,
        'colunas' => [
            'id'                => ['tipo' => 'INT NOT NULL AUTO_INCREMENT', 'obs' => 'Chave primária'],
            'lider_id'          => ['tipo' => 'INT NOT NULL', 'obs' => 'FK para liderancas.id'],
            'equipe_id'         => ['tipo' => 'INT NULL', 'obs' => 'FK para lideranca_equipes.id'],
            'nome'              => ['tipo' => 'VARCHAR(150) NOT NULL', 'obs' => 'Nome do membro'],
            'apelido'           => ['tipo' => 'VARCHAR(100) NULL', 'obs' => 'Apelido opcional'],
            'telefone'          => ['tipo' => 'VARCHAR(30) NULL', 'obs' => 'Contato'],
            'comunidade_bairro' => ['tipo' => 'VARCHAR(150) NULL', 'obs' => 'Comunidade ou bairro'],
            'funcao'            => ['tipo' => 'VARCHAR(100) NULL', 'obs' => 'Função / papel na equipe'],
            'expectativa_votos' => ['tipo' => 'INT NOT NULL DEFAULT 0', 'obs' => 'Meta individual de votos'],
            'ativo'             => ['tipo' => 'TINYINT(1) NOT NULL DEFAULT 1', 'obs' => '1=Ativo, 0=Inativo'],
            'origem'            => ['tipo' => "VARCHAR(20) NOT NULL DEFAULT 'cadastro'", 'obs' => 'cadastro ou teste'],
        ],
        'create_sql' => "CREATE TABLE `lideranca_membros` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `lider_id` INT NOT NULL,
  `equipe_id` INT NULL,
  `nome` VARCHAR(150) NOT NULL,
  `apelido` VARCHAR(100) NULL,
  `telefone` VARCHAR(30) NULL,
  `comunidade_bairro` VARCHAR(150) NULL,
  `funcao` VARCHAR(100) NULL,
  `expectativa_votos` INT NOT NULL DEFAULT 0,
  `ativo` TINYINT(1) NOT NULL DEFAULT 1,
  `origem` VARCHAR(20) NOT NULL DEFAULT 'cadastro',
  PRIMARY KEY (`id`),
  KEY `idx_membro_lider` (`lider_id`),
  KEY `idx_membro_equipe` (`equipe_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
    ],

    // Tabelas de vínculo de seções (verificadas como apoio aos relatórios)
    'coordenador_secao' => [
        'descricao' => 'Seções eleitorais vinculadas ao coordenador',
        'obrigatoria' => false,
        'colunas' => [
            'coordenador_id' => ['tipo' => 'INT NOT NULL', 'obs' => 'FK coordenadores.id'],
            'numeroZona'     => ['tipo' => 'INT NOT NULL', 'obs' => 'Número da zona'],
            'numeroSecao'    => ['tipo' => 'INT NOT NULL', 'obs' => 'Número da seção'],
        ],
        'create_sql' => "CREATE TABLE `coordenador_secao` (
  `coordenador_id` INT NOT NULL,
  `numeroZona` INT NOT NULL,
  `numeroSecao` INT NOT NULL,
  PRIMARY KEY (`coordenador_id`, `numeroZona`, `numeroSecao`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
    ],

    'lider_secao' => [
        'descricao' => 'Seções eleitorais vinculadas à liderança',
        'obrigatoria' => false,
        'colunas' => [
            'lider_id'    => ['tipo' => 'INT NOT NULL', 'obs' => 'FK liderancas.id'],
            'numeroZona'  => ['tipo' => 'INT NOT NULL', 'obs' => 'Número da zona'],
            'numeroSecao' => ['tipo' => 'INT NOT NULL', 'obs' => 'Número da seção'],
        ],
        'create_sql' => "CREATE TABLE `lider_secao` (
  `lider_id` INT NOT NULL,
  `numeroZona` INT NOT NULL,
  `numeroSecao` INT NOT NULL,
  PRIMARY KEY (`lider_id`, `numeroZona`, `numeroSecao`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
    ],

    'lideranca_equipe_secao' => [
        'descricao' => 'Seções eleitorais vinculadas diretamente à equipe (opcional)',
        'obrigatoria' => false,
        'colunas' => [
            'equipe_id'   => ['tipo' => 'INT NOT NULL', 'obs' => 'FK lideranca_equipes.id'],
            'numeroZona'  => ['tipo' => 'INT NOT NULL', 'obs' => 'Número da zona'],
            'numeroSecao' => ['tipo' => 'INT NOT NULL', 'obs' => 'Número da seção'],
        ],
        'create_sql' => "CREATE TABLE `lideranca_equipe_secao` (
  `equipe_id` INT NOT NULL,
  `numeroZona` INT NOT NULL,
  `numeroSecao` INT NOT NULL,
  PRIMARY KEY (`equipe_id`, `numeroZona`, `numeroSecao`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
    ],

    'lideranca_membro_secao' => [
        'descricao' => 'Seções eleitorais vinculadas ao membro (opcional)',
        'obrigatoria' => false,
        'colunas' => [
            'membro_id'   => ['tipo' => 'INT NOT NULL', 'obs' => 'FK lideranca_membros.id'],
            'numeroZona'  => ['tipo' => 'INT NOT NULL', 'obs' => 'Número da zona'],
            'numeroSecao' => ['tipo' => 'INT NOT NULL', 'obs' => 'Número da seção'],
        ],
        'create_sql' => "CREATE TABLE `lideranca_membro_secao` (
  `membro_id` INT NOT NULL,
  `numeroZona` INT NOT NULL,
  `numeroSecao` INT NOT NULL,
  PRIMARY KEY (`membro_id`, `numeroZona`, `numeroSecao`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;",
    ],
];

// ============================================================
// ANÁLISE DO BANCO ATUAL
// ============================================================
$tabelasExistentes = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
$tabelasExistentesLower = array_map('strtolower', $tabelasExistentes);

$resultado = [];
$sqlCorrecoes = [];
$totalTabelasFaltando = 0;
$totalCamposFaltando = 0;

foreach ($estruturaEsperada as $nomeTab => $def) {
    $existe = in_array(strtolower($nomeTab), $tabelasExistentesLower, true);
    $item = [
        'tabela'      => $nomeTab,
        'descricao'   => $def['descricao'],
        'obrigatoria' => $def['obrigatoria'],
        'existe'      => $existe,
        'faltando'    => [],
        'presentes'   => [],
        'extras'      => [],
    ];

    if (!$existe) {
        if ($def['obrigatoria']) $totalTabelasFaltando++;
        $sqlCorrecoes[] = "-- Tabela faltando: $nomeTab\n" . $def['create_sql'];
    } else {
        $colsReais = [];
        foreach ($pdo->query("SHOW COLUMNS FROM `$nomeTab`") as $c) {
            $colsReais[$c['Field']] = $c;
        }
        $colsReaisLower = array_change_key_case($colsReais, CASE_LOWER);

        foreach ($def['colunas'] as $colEsp => $infoEsp) {
            $colLower = strtolower($colEsp);
            if (isset($colsReaisLower[$colLower])) {
                $item['presentes'][] = [
                    'campo'      => $colEsp,
                    'tipo_atual' => $colsReaisLower[$colLower]['Type'],
                    'null'       => $colsReaisLower[$colLower]['Null'],
                    'default'    => $colsReaisLower[$colLower]['Default'],
                    'obs'        => $infoEsp['obs'],
                ];
            } else {
                $item['faltando'][] = [
                    'campo' => $colEsp,
                    'tipo'  => $infoEsp['tipo'],
                    'obs'   => $infoEsp['obs'],
                ];
                $totalCamposFaltando++;
                $sqlCorrecoes[] = "ALTER TABLE `$nomeTab` ADD COLUMN `$colEsp` {$infoEsp['tipo']};";
            }
        }

        // Campos extras que existem no banco mas não estão na lista esperada
        $espLower = array_map('strtolower', array_keys($def['colunas']));
        foreach ($colsReais as $nomeReal => $dadosReal) {
            if (!in_array(strtolower($nomeReal), $espLower, true)) {
                $item['extras'][] = [
                    'campo' => $nomeReal,
                    'tipo'  => $dadosReal['Type'],
                ];
            }
        }
    }

    $resultado[] = $item;
}

$sqlCompleto = implode("\n\n", $sqlCorrecoes);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Verificar Estrutura do Banco</title>
<style>
    * { box-sizing: border-box; }
    body { font-family: Arial, sans-serif; margin: 20px; background: #f5f7fa; color: #333; }
    a.voltar { color: #0069d9; text-decoration: none; font-weight: bold; font-size: 14px; }
    a.voltar:hover { text-decoration: underline; }
    h1 { margin: 10px 0 4px; font-size: 22px; color: #1f2d3d; }
    .sub { font-size: 13px; color: #666; margin-bottom: 18px; }

    .kpis { display: flex; gap: 14px; flex-wrap: wrap; margin-bottom: 20px; }
    .kpi {
        background: #fff; border-radius: 8px; padding: 14px 20px;
        box-shadow: 0 1px 3px rgba(0,0,0,.09); min-width: 190px;
        border-left: 5px solid #28a745;
    }
    .kpi.erro { border-left-color: #dc3545; }
    .kpi.info { border-left-color: #0069d9; }
    .kpi .rot { font-size: 11px; text-transform: uppercase; color: #666; font-weight: bold; }
    .kpi .val { font-size: 24px; font-weight: bold; margin-top: 4px; color: #1f2d3d; }

    .card {
        background: #fff; border-radius: 8px; margin-bottom: 18px;
        box-shadow: 0 1px 4px rgba(0,0,0,.08); overflow: hidden;
        border: 1px solid #dee2e6;
    }
    .card-head {
        background: #1f3a60; color: #fff; padding: 11px 16px;
        display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;
    }
    .card-head.faltando { background: #a71d2a; }
    .card-head.opcional-off { background: #6c757d; }
    .card-head strong { font-size: 15px; }
    .card-body { padding: 12px 16px; }

    .badge {
        display: inline-block; padding: 2px 9px; border-radius: 12px;
        font-size: 11px; font-weight: bold;
    }
    .b-ok   { background: #d4f5dd; color: #1c7a34; }
    .b-erro { background: #fdecea; color: #a71d2a; }
    .b-opc  { background: #e9ecef; color: #495057; }
    .b-warn { background: #fff3cd; color: #856404; }

    table { border-collapse: collapse; width: 100%; font-size: 12.5px; }
    th, td { border: 1px solid #e2e6ea; padding: 6px 10px; text-align: left; }
    th { background: #f1f3f5; color: #333; }
    tr.row-falta td { background: #fff5f5; color: #a71d2a; font-weight: bold; }
    code { background: #f1f3f5; padding: 1px 5px; border-radius: 3px; font-size: 12px; }

    .sql-box {
        background: #1e1e1e; color: #d4d4d4; padding: 14px;
        border-radius: 6px; font-family: 'Courier New', monospace;
        font-size: 12.5px; white-space: pre-wrap; overflow-x: auto;
        margin-top: 8px;
    }
    .btn-copy {
        background: #0069d9; color: #fff; border: none; border-radius: 4px;
        padding: 7px 14px; font-size: 13px; font-weight: bold; cursor: pointer;
    }
    .btn-copy:hover { background: #0053b3; }
</style>
</head>
<body>

<a href="index_card.php" class="voltar">&larr; Voltar ao menu</a>

<h1>🔍 Verificador de Estrutura do Banco de Dados</h1>
<div class="sub">
    Banco analisado: <strong><?= htmlspecialchars($DB_NAME) ?></strong> em <code><?= htmlspecialchars($DB_HOST) ?></code> ·
    Executado em <?= date('d/m/Y H:i:s') ?>
</div>

<div class="kpis">
    <div class="kpi info">
        <div class="rot">Tabelas verificadas</div>
        <div class="val"><?= count($resultado) ?></div>
    </div>
    <div class="kpi <?= $totalTabelasFaltando > 0 ? 'erro' : '' ?>">
        <div class="rot">Tabelas obrigatórias faltando</div>
        <div class="val"><?= $totalTabelasFaltando ?></div>
    </div>
    <div class="kpi <?= $totalCamposFaltando > 0 ? 'erro' : '' ?>">
        <div class="rot">Campos faltando</div>
        <div class="val"><?= $totalCamposFaltando ?></div>
    </div>
</div>

<?php if ($sqlCompleto !== ''): ?>
<div class="card">
    <div class="card-head">
        <strong>🛠️ SQL sugerido para criar o que falta</strong>
        <button type="button" class="btn-copy" onclick="copiarSQL()">📋 Copiar SQL</button>
    </div>
    <div class="card-body">
        <div style="font-size:12.5px;color:#555;margin-bottom:6px;">
            Revise os comandos abaixo antes de rodar no phpMyAdmin ou Workbench do servidor remoto.
            Tabelas opcionais também foram incluídas caso queira usá-las.
        </div>
        <div class="sql-box" id="sql-sugerido"><?= htmlspecialchars($sqlCompleto) ?></div>
    </div>
</div>
<?php else: ?>
<div class="card">
    <div class="card-head" style="background:#28a745;">
        <strong>✅ Tudo certo!</strong>
    </div>
    <div class="card-body">
        Todas as tabelas e campos esperados foram encontrados neste banco de dados.
    </div>
</div>
<?php endif; ?>

<?php foreach ($resultado as $item):
    if (!$item['existe']) {
        $headCls = $item['obrigatoria'] ? 'faltando' : 'opcional-off';
    } elseif (!empty($item['faltando'])) {
        $headCls = 'faltando';
    } else {
        $headCls = '';
    }
?>
<div class="card">
    <div class="card-head <?= $headCls ?>">
        <div>
            <strong><code><?= htmlspecialchars($item['tabela']) ?></code></strong>
            <span style="font-size:12px;opacity:.9;"> — <?= htmlspecialchars($item['descricao']) ?></span>
        </div>
        <div>
            <?php if (!$item['existe']): ?>
                <span class="badge <?= $item['obrigatoria'] ? 'b-erro' : 'b-opc' ?>">
                    <?= $item['obrigatoria'] ? 'TABELA FALTANDO' : 'Opcional (não existe)' ?>
                </span>
            <?php elseif (!empty($item['faltando'])): ?>
                <span class="badge b-erro"><?= count($item['faltando']) ?> campo(s) faltando</span>
            <?php else: ?>
                <span class="badge b-ok">OK</span>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($item['existe']): ?>
    <div class="card-body">
        <table>
            <thead>
                <tr>
                    <th style="width:190px;">Campo</th>
                    <th style="width:110px;">Status</th>
                    <th style="width:200px;">Tipo (atual / esperado)</th>
                    <th>Observação</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($item['faltando'] as $f): ?>
                <tr class="row-falta">
                    <td><?= htmlspecialchars($f['campo']) ?></td>
                    <td><span class="badge b-erro">FALTANDO</span></td>
                    <td><?= htmlspecialchars($f['tipo']) ?></td>
                    <td><?= htmlspecialchars($f['obs']) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php foreach ($item['presentes'] as $p): ?>
                <tr>
                    <td><strong><?= htmlspecialchars($p['campo']) ?></strong></td>
                    <td><span class="badge b-ok">OK</span></td>
                    <td><code><?= htmlspecialchars($p['tipo_atual']) ?></code></td>
                    <td><?= htmlspecialchars($p['obs']) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php foreach ($item['extras'] as $ex): ?>
                <tr>
                    <td><?= htmlspecialchars($ex['campo']) ?></td>
                    <td><span class="badge b-warn">EXTRA</span></td>
                    <td><code><?= htmlspecialchars($ex['tipo']) ?></code></td>
                    <td style="color:#666;font-style:italic;">Existe no banco, mas não está na lista esperada</td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
<?php endforeach; ?>

<script>
function copiarSQL() {
    const el = document.getElementById('sql-sugerido');
    if (!el) return;
    navigator.clipboard.writeText(el.innerText).then(() => {
        alert('SQL copiado para a área de transferência!');
    }).catch(() => {
        const range = document.createRange();
        range.selectNode(el);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
        document.execCommand('copy');
        alert('SQL copiado!');
    });
}
</script>

</body>
</html>