<?php
// index_card.php — Menu principal em cards com navegação por abas. Requer login.
// ------------------------------------------------------------
// Conexão automática (localhost ou remoto)
// ------------------------------------------------------------
require_once __DIR__ . '/conn_eleicoes.php';

// Autenticação (usa $pdo carregado acima)
require_once __DIR__ . '/auth.php';
date_default_timezone_set('America/Sao_Paulo');

// ------------------------------------------------------------
// DETECÇÃO DE AMBIENTE
//   1) Tenta usar os globais definidos pelo conn_eleicoes.php
//   2) Se não existirem, detecta pelo $DB_HOST
// ------------------------------------------------------------
$__amb       = $GLOBALS['APP_ENV_ATUAL']     ?? null;
$__banco     = $GLOBALS['APP_DB_ATUAL']      ?? ($DB_NAME ?? '—');
$__hostReal  = $GLOBALS['APP_DB_HOST_ATUAL'] ?? ($DB_HOST ?? '—');

if ($__amb === null || $__amb === '' || $__amb === 'desconhecido') {
    $h = strtolower(trim((string)$__hostReal));
    $__amb = in_array($h, ['localhost', '127.0.0.1', '::1', ''], true)
        ? 'local'
        : 'producao';
}

$__ehLocal   = ($__amb === 'local');
$__labelAmb  = $__ehLocal ? 'LOCALHOST' : 'REMOTO';
$__iconeAmb  = $__ehLocal ? '🖥' : '🌐';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Menu — Eleições PE</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: Arial, sans-serif;
            background: #f5f7fa;
            color: #333;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }

        /* ============================================================
           BANNER DE AMBIENTE (topo da página)
           ============================================================ */
        .topo-banner {
            display: flex;
            align-items: center;
            justify-content: center;
            flex-wrap: wrap;
            gap: 10px;
            padding: 9px 20px;
            font-size: 12.5px;
            font-weight: bold;
            letter-spacing: .3px;
            color: #fff;
            box-shadow: 0 2px 6px rgba(0,0,0,.18);
            position: relative;
            z-index: 200;
        }
        .topo-banner.local {
            background: linear-gradient(90deg, #1e7e34, #28a745, #20c997);
        }
        .topo-banner.remoto {
            background: linear-gradient(90deg, #a71d2a, #dc3545, #e4606d);
        }
        .topo-banner .icone { font-size: 15px; line-height: 1; }
        .topo-banner .label { font-size: 12px; }
        .topo-banner .label strong,
        .topo-banner .info strong {
            background: rgba(255,255,255,.28);
            padding: 2px 10px;
            border-radius: 10px;
            font-weight: bold;
            letter-spacing: .4px;
            color: #fff;
        }
        .topo-banner .sep { opacity: .55; font-size: 14px; }
        .topo-banner .info { font-weight: normal; opacity: .95; font-size: 12px; }
        .topo-banner .pulsar {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #fff;
            box-shadow: 0 0 0 rgba(255,255,255,.7);
            animation: pulso-banner 1.8s infinite;
        }
        @keyframes pulso-banner {
            0%   { box-shadow: 0 0 0 0 rgba(255,255,255,.7); }
            70%  { box-shadow: 0 0 0 8px rgba(255,255,255,0); }
            100% { box-shadow: 0 0 0 0 rgba(255,255,255,0); }
        }

        /* ============================================================
           CABEÇALHO SUPERIOR (Marca + Usuário)
           ============================================================ */
        .top-header {
            background: #ffffff;
            border-bottom: 1px solid #e3e3e3;
            box-shadow: 0 1px 3px rgba(0,0,0,.06);
            padding: 12px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
        }
        .top-header .marca {
            font-weight: bold;
            color: #0069d9;
            font-size: 16px;
            letter-spacing: .3px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .top-header .marca .versao {
            font-size: 11px;
            font-weight: normal;
            background: #e7f3ff;
            color: #0056b3;
            padding: 3px 8px;
            border-radius: 10px;
        }

        .usuario-box {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }
        .usuario-box .nome {
            font-size: 13px;
            color: #333;
            font-weight: bold;
        }
        .usuario-box .nome .saudacao {
            font-weight: normal;
            color: #888;
            margin-right: 3px;
        }
        .usuario-box .perfil-tag {
            font-size: 10px;
            padding: 3px 9px;
            border-radius: 8px;
            font-weight: bold;
            letter-spacing: .5px;
            background: #e6f0fa;
            color: #0069d9;
        }
        .usuario-box .perfil-tag.perfil-super { background: #dc3545; color: #fff; }
        .usuario-box .perfil-tag.perfil-admin { background: #fff3cd; color: #856404; }
        .usuario-box .perfil-tag.perfil-consulta { background: #e6f0fa; color: #0069d9; }

        .usuario-box .btn-sair {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 6px 12px;
            background: #fff;
            color: #dc3545;
            border: 1.5px solid #dc3545;
            border-radius: 5px;
            font-size: 12.5px;
            font-weight: bold;
            text-decoration: none;
            transition: background .15s, color .15s;
        }
        .usuario-box .btn-sair:hover {
            background: #dc3545;
            color: #fff;
        }

        /* ============================================================
           CONTEÚDO PRINCIPAL
           ============================================================ */
        .conteudo {
            flex: 1;
            max-width: 1200px;
            margin: 28px auto 40px;
            padding: 0 20px;
            width: 100%;
        }

        .cabecalho-pagina {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 20px;
            padding-bottom: 14px;
            border-bottom: 2px solid #e3e8ee;
        }
        .cabecalho-pagina h1 {
            color: #0069d9;
            font-size: 24px;
        }
        .cabecalho-pagina .subtitulo {
            color: #666;
            font-size: 14px;
        }

        /* ============================================================
           NAVEGAÇÃO POR ABAS (TABS)
           ============================================================ */
        .tabs-nav {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 0;
            border-bottom: 2px solid #dce3ec;
            padding-bottom: 0;
        }
        .tab-btn {
            appearance: none;
            border: 1px solid #dce3ec;
            border-bottom: none;
            background: #eef2f7;
            color: #4a5568;
            font-family: inherit;
            font-size: 14px;
            font-weight: bold;
            padding: 11px 18px;
            border-radius: 8px 8px 0 0;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            position: relative;
            top: 2px;
            transition: background .15s, color .15s, border-color .15s;
        }
        .tab-btn:hover {
            background: #ffffff;
            color: #1a202c;
        }
        .tab-btn .tab-badge {
            font-size: 11px;
            padding: 2px 7px;
            border-radius: 10px;
            background: rgba(0, 0, 0, 0.08);
            color: inherit;
            font-weight: bold;
        }

        /* Aba ativa por cor de seção */
        .tab-btn.active {
            background: #ffffff;
            border-color: #dce3ec;
            border-bottom: 2px solid #ffffff;
            z-index: 2;
        }
        .tab-btn[data-tab="candidatos"].active {
            color: #0f766e;
            border-top: 3px solid #0d9488;
        }
        .tab-btn[data-tab="geral"].active {
            color: #0069d9;
            border-top: 3px solid #0069d9;
        }
        .tab-btn[data-tab="equipe"].active {
            color: #1e7e34;
            border-top: 3px solid #28a745;
        }
        .tab-btn[data-tab="zonas"].active {
            color: #59359a;
            border-top: 3px solid #6f42c1;
        }
        .tab-btn[data-tab="secoes"].active {
            color: #c96008;
            border-top: 3px solid #fd7e14;
        }
        .tab-btn[data-tab="admin"].active {
            color: #856404;
            border-top: 3px solid #ffc107;
        }
        .tab-btn[data-tab="admin"].tab-super.active {
            color: #a71d2a;
            border-top: 3px solid #dc3545;
        }

        /* Painel da Aba */
        .tabs-container {
            background: #ffffff;
            border: 1px solid #dce3ec;
            border-top: none;
            border-radius: 0 0 10px 10px;
            padding: 24px;
            box-shadow: 0 3px 10px rgba(0, 0, 0, .04);
        }
        .tab-pane {
            display: none;
            animation: fadeInTab .18s ease-in-out;
        }
        .tab-pane.active {
            display: block;
        }
        @keyframes fadeInTab {
            from { opacity: 0; transform: translateY(4px); }
            to   { opacity: 1; transform: translateY(0); }
        }

        /* ============================================================
           SUBSEÇÃO DENTRO DA ABA
           ============================================================ */
        .subsecao {
            margin-top: 22px;
            padding: 16px;
            background: #eef6f3;
            border: 1px solid #d1e9e0;
            border-left: 4px solid #20c997;
            border-radius: 8px;
        }
        .subsecao-titulo {
            font-size: 14px;
            font-weight: bold;
            color: #138563;
            margin-bottom: 12px;
            display: flex;
            align-items: center;
            gap: 7px;
            letter-spacing: .2px;
        }

        /* Subseção Financeiro */
        .subsecao.subsecao-financeiro {
            background: #edf8f7;
            border-color: #ccebe8;
            border-left: 4px solid #0d9488;
        }
        .subsecao.subsecao-financeiro .subsecao-titulo {
            color: #0f766e;
        }

        /* ============================================================
           CARDS
           ============================================================ */
        .cards-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
            gap: 16px;
        }

        .menu-card {
            background: #ffffff;
            border: 1px solid #e1e6ed;
            border-top: 4px solid #0069d9;
            border-radius: 8px;
            padding: 18px 16px;
            text-decoration: none;
            color: #333;
            display: flex;
            align-items: center;
            gap: 14px;
            box-shadow: 0 2px 5px rgba(0,0,0,.05);
            transition: transform .15s ease, box-shadow .15s ease, border-color .15s ease, background .15s ease;
        }
        .menu-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 6px 16px rgba(0, 105, 217, .14);
            border-color: #b8d6f8;
            background: #f9fcff;
        }

        .menu-card .card-icone {
            width: 44px;
            height: 44px;
            border-radius: 10px;
            background: #eef5ff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 22px;
            flex-shrink: 0;
        }
        .menu-card .card-info {
            display: flex;
            flex-direction: column;
            gap: 4px;
            min-width: 0;
        }
        .menu-card .card-codigo {
            font-size: 11px;
            font-weight: bold;
            text-transform: uppercase;
            color: #0069d9;
            letter-spacing: .5px;
        }
        .menu-card .card-titulo {
            font-size: 14.5px;
            font-weight: bold;
            color: #222;
            line-height: 1.3;
        }

        /* Variações de cor por grupo */
        .grupo-candidatos .menu-card { border-top-color: #0d9488; }
        .grupo-candidatos .menu-card .card-icone { background: #e6f7f5; }
        .grupo-candidatos .menu-card .card-codigo { color: #0f766e; }

        .grupo-equipe .menu-card { border-top-color: #28a745; }
        .grupo-equipe .menu-card .card-icone { background: #eaf7ed; }
        .grupo-equipe .menu-card .card-codigo { color: #1e7e34; }

        .grupo-equipe .menu-card.card-cadastro { border-top-color: #20c997; }
        .grupo-equipe .menu-card.card-cadastro .card-icone { background: #e6faf4; }
        .grupo-equipe .menu-card.card-cadastro .card-codigo { color: #138563; }

        .menu-card.card-financeiro { border-top-color: #0d9488; }
        .menu-card.card-financeiro .card-icone { background: #e6f7f5; }
        .menu-card.card-financeiro .card-codigo { color: #0f766e; }

        .grupo-zonas .menu-card { border-top-color: #6f42c1; }
        .grupo-zonas .menu-card .card-icone { background: #f2ecfb; }
        .grupo-zonas .menu-card .card-codigo { color: #59359a; }

        .grupo-secoes .menu-card { border-top-color: #fd7e14; }
        .grupo-secoes .menu-card .card-icone { background: #fff3e8; }
        .grupo-secoes .menu-card .card-codigo { color: #c96008; }

        .grupo-admin .menu-card { border-top-color: #ffc107; }
        .grupo-admin .menu-card .card-icone { background: #fff8e1; }
        .grupo-admin .menu-card .card-codigo { color: #856404; }

        .grupo-admin .menu-card.card-financeiro { border-top-color: #0d9488; }
        .grupo-admin .menu-card.card-financeiro .card-icone { background: #e6f7f5; }
        .grupo-admin .menu-card.card-financeiro .card-codigo { color: #0f766e; }

        .grupo-admin.grupo-super .menu-card.admin-destaque {
            border-top-color: #dc3545;
        }
        .grupo-admin.grupo-super .menu-card.admin-destaque .card-icone {
            background: #fdecea;
        }
        .grupo-admin.grupo-super .menu-card.admin-destaque .card-codigo,
        .grupo-admin.grupo-super .menu-card.admin-destaque .card-titulo {
            color: #a71d2a;
        }

        /* ============================================================
           RODAPÉ
           ============================================================ */
        .rodape {
            background: #ffffff;
            border-top: 1px solid #e3e3e3;
            padding: 18px 20px;
            text-align: center;
            font-size: 13px;
            color: #666;
            box-shadow: 0 -1px 3px rgba(0,0,0,.04);
        }
        .rodape .autor { font-weight: bold; color: #0069d9; }
        .rodape .ano { color: #444; }
        .rodape .direitos { color: #888; font-size: 12px; }

        @media (max-width: 768px) {
            .tabs-nav {
                flex-direction: column;
                border-bottom: none;
                gap: 6px;
                margin-bottom: 12px;
            }
            .tab-btn {
                border: 1px solid #dce3ec;
                border-radius: 6px;
                top: 0;
                justify-content: space-between;
            }
            .tab-btn.active {
                border-bottom: 1px solid #dce3ec;
            }
            .tabs-container {
                border-top: 1px solid #dce3ec;
                border-radius: 8px;
                padding: 16px;
            }
            .cards-grid { grid-template-columns: 1fr; }
            .topo-banner { font-size: 11.5px; padding: 8px 12px; gap: 6px; }
        }
    </style>
</head>
<body>

<?php
// ------------------------------------------------------------
// Dados do usuário logado
// ------------------------------------------------------------
$__u = usuarioLogado();

// ------------------------------------------------------------
// Perfil do usuário (3 níveis)
// ------------------------------------------------------------
$__perfil       = $__u['perfil'];
$__ehSuper      = ($__perfil === 'superadmin');
$__ehAdminNivel = ($__perfil === 'admin');
$__ehAdmin      = ($__ehSuper || $__ehAdminNivel);
$__rotuloPerfil = function_exists('rotuloPerfil')
                    ? rotuloPerfil($__perfil)
                    : strtoupper($__perfil);
$__classePerfil = function_exists('classePerfil')
                    ? classePerfil($__perfil)
                    : ('perfil-' . $__perfil);

// A aba "⚙ Admin" aparece para admin e superadmin
// (admin vê apenas "Usuários"; superadmin vê todas as opções)
$__mostrarAdmin = $__ehAdmin;
?>

<!-- BANNER DE AMBIENTE -->
<div class="topo-banner <?= $__ehLocal ? 'local' : 'remoto' ?>">
    <span class="pulsar"></span>
    <span class="icone"><?= $__iconeAmb ?></span>
    <span class="label">Ambiente: <strong><?= htmlspecialchars($__labelAmb) ?></strong></span>
    <span class="sep">·</span>
    <span class="info">Host: <strong><?= htmlspecialchars($__hostReal) ?></strong></span>
    <span class="sep">·</span>
    <span class="info">Banco: <strong><?= htmlspecialchars($__banco) ?></strong></span>
</div>

<!-- CABEÇALHO SUPERIOR -->
<header class="top-header">
    <div class="marca">
        🗳 Eleições PE 2026
        <span class="versao">VERSÃO BETA 1.3 - DEZ/2026</span>
    </div>

    <div class="usuario-box">
        <span class="nome">
            <span class="saudacao">👤 Olá,</span>
            <?= htmlspecialchars($__u['nome']) ?>
        </span>
        <span class="perfil-tag <?= htmlspecialchars($__classePerfil) ?>">
            <?= htmlspecialchars($__rotuloPerfil) ?>
        </span>
        <a href="logout.php" class="btn-sair">⏻ Sair</a>
    </div>
</header>

<main class="conteudo">
    <div class="cabecalho-pagina">
        <h1>Menu Principal — Eleições PE</h1>
        <span class="subtitulo">Selecione uma aba e clique no módulo para abrir em nova janela</span>
    </div>

    <!-- BARRA DE ABAS -->
    <nav class="tabs-nav" role="tablist">
        <button type="button" class="tab-btn active" data-tab="candidatos" role="tab" aria-selected="true">
            <span>🧑 Candidatos</span>
            <span class="tab-badge">1</span>
        </button>

        <button type="button" class="tab-btn" data-tab="equipe" role="tab" aria-selected="false">
            <span>👥 Coordenadores e Lideranças</span>
            <span class="tab-badge">7</span>
        </button>

        <button type="button" class="tab-btn" data-tab="geral" role="tab" aria-selected="false">
            <span>📋 Votação</span>
            <span class="tab-badge">6</span>
        </button>

        <button type="button" class="tab-btn" data-tab="zonas" role="tab" aria-selected="false">
            <span>🗳️ Cadastro de Zonas</span>
            <span class="tab-badge">5</span>
        </button>

        <?php if ($__mostrarAdmin): ?>
        <button type="button" class="tab-btn <?= $__ehSuper ? 'tab-super' : '' ?>" data-tab="admin" role="tab" aria-selected="false">
            <span>⚙ Admin</span>
            <span class="tab-badge"><?= $__ehSuper ? '8' : '1' ?></span>
        </button>
        <?php endif; ?>
    </nav>

    <!-- CONTEÚDO DAS ABAS -->
    <div class="tabs-container">

        <!-- ABA 0: CANDIDATOS -->
        <section id="tab-candidatos" class="tab-pane grupo-candidatos active" role="tabpanel">
            <div class="cards-grid">
                <a href="lista_candidatos.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">🧑</span>
                    <div class="card-info">
                        <span class="card-codigo">CD1</span>
                        <span class="card-titulo">Lista de Candidatos</span>
                    </div>
                </a>
            </div>
        </section>

        <!-- ABA 1: EQUIPE -->
        <section id="tab-equipe" class="tab-pane grupo-equipe" role="tabpanel">

            <!-- SUBSEÇÃO: CADASTROS -->
            <div class="subsecao">
                <h3 class="subsecao-titulo">📝 Cadastros</h3>
                <div class="cards-grid">
                    <a href="cadastrar_coordenadores.php" target="_blank" rel="noopener noreferrer" class="menu-card card-cadastro">
                        <span class="card-icone">👔</span>
                        <div class="card-info">
                            <span class="card-codigo">CC1 · Cadastro</span>
                            <span class="card-titulo">Cad. Coordenadores</span>
                        </div>
                    </a>

                    <a href="cadastrar_liderancas.php" target="_blank" rel="noopener noreferrer" class="menu-card card-cadastro">
                        <span class="card-icone">🤝</span>
                        <div class="card-info">
                            <span class="card-codigo">CL1 · Cadastro</span>
                            <span class="card-titulo">Cad. Lideranças e Grupos</span>
                        </div>
                    </a>

                    <a href="gerenciar_equipes.php" target="_blank" rel="noopener noreferrer" class="menu-card card-cadastro">
                        <span class="card-icone">🤝</span>
                        <div class="card-info">
                            <span class="card-codigo">CE1 · Cadastro</span>
                            <span class="card-titulo">Cad. Equipes</span>
                        </div>
                    </a>   

                </div>
            </div><br>

            <div class="cards-grid">
                <a href="ranking_coordenadores.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">🏆</span>
                    <div class="card-info">
                        <span class="card-codigo">L1</span>
                        <span class="card-titulo">Listagem de Coordenadores</span>
                    </div>
                </a>

                <a href="relatorio_liderancas.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">🥇</span>
                    <div class="card-info">
                        <span class="card-codigo">L2</span>
                        <span class="card-titulo">Listagem de Lideranças</span>
                    </div>
                </a>

                <a href="listar_equipes.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">🥇</span>
                    <div class="card-info">
                        <span class="card-codigo">L3</span>
                        <span class="card-titulo">Listagem de Equipes</span>
                    </div>
                </a> 

                <a href="listar_membros.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">🥇</span>
                    <div class="card-info">
                        <span class="card-codigo">L4</span>
                        <span class="card-titulo">Listagem de Membros das Equipes</span>
                    </div>
                </a>                                 

                <a href="relatorio_desempenho.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">📊</span>
                    <div class="card-info">
                        <span class="card-codigo">R1</span>
                        <span class="card-titulo">Relatório de Desempenho</span>
                    </div>
                </a>

                <a href="mapa_calor_equipe.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">🗺️</span>
                    <div class="card-info">
                        <span class="card-codigo">C4</span>
                        <span class="card-titulo">Mapa de Calor da Equipe</span>
                    </div>
                </a>
            </div>
        </section>

        <!-- ABA 2: GERAL -->
        <section id="tab-geral" class="tab-pane grupo-geral" role="tabpanel">
            <div class="cards-grid">
                <a href="candidatos_campanhas.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">🧑</span>
                    <div class="card-info">
                        <span class="card-codigo">G1</span>
                        <span class="card-titulo">Listagem Geral</span>
                    </div>
                </a>

                <a href="regioes.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">🌎</span>
                    <div class="card-info">
                        <span class="card-codigo">G2</span>
                        <span class="card-titulo">Votos por Região</span>
                    </div>
                </a>

                <a href="regioes_candidatos.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">🌎</span>
                    <div class="card-info">
                        <span class="card-codigo">G3</span>
                        <span class="card-titulo">Votos 2 Cand. por Regiões</span>
                    </div>
                </a>

                <a href="mapa_municipios.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">📊</span>
                    <div class="card-info">
                        <span class="card-codigo">G4</span>
                        <span class="card-titulo">Votos Mapa por Município</span>
                    </div>
                </a>

                <a href="mapa_calor_dois_v2.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">🔥</span>
                    <div class="card-info">
                        <span class="card-codigo">G5</span>
                        <span class="card-titulo">Mapa Comparativo 2 Candidatos</span>
                    </div>
                </a>
            </div>
        </section>

        <!-- ABA 3: ZONAS -->
        <section id="tab-zonas" class="tab-pane grupo-zonas" role="tabpanel">
            <div class="cards-grid">
                <a href="zonas_lista.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">👁️</span>
                    <div class="card-info">
                        <span class="card-codigo">Z1</span>
                        <span class="card-titulo">Pesquisar Zonas, Seções e Locais</span>
                    </div>
                </a>

                <a href="zonas.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">👁️</span>
                    <div class="card-info">
                        <span class="card-codigo">Z2</span>
                        <span class="card-titulo">Zonas com Mapa</span>
                    </div>
                </a>

                <a href="zonas_bairros.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">👁️</span>
                    <div class="card-info">
                        <span class="card-codigo">Z3</span>
                        <span class="card-titulo">Consultar Votos Zonas/Bairros</span>
                    </div>
                </a>

                <a href="bairro_regiao_editor.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">👁️</span>
                    <div class="card-info">
                        <span class="card-codigo">Z4</span>
                        <span class="card-titulo">Editar Bairros/Região</span>
                    </div>
                </a>

                <a href="editar_zonas.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">✏️</span>
                    <div class="card-info">
                        <span class="card-codigo">Z5</span>
                        <span class="card-titulo">Editar Zonas</span>
                    </div>
                </a>
            </div>
        </section>

        <!-- ABA 4: SEÇÕES -->
        <section id="tab-secoes" class="tab-pane grupo-secoes" role="tabpanel">
            <div class="cards-grid">
                <a href="municipio_zonas_secoes_list.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                    <span class="card-icone">👁️</span>
                    <div class="card-info">
                        <span class="card-codigo">S1</span>
                        <span class="card-titulo">Consultar Votos por Zonas e Seções</span>
                    </div>
                </a>
            </div>
        </section>

        <!-- ABA 5: ADMIN -->
        <?php if ($__mostrarAdmin): ?>
        <section id="tab-admin" class="tab-pane grupo-admin <?= $__ehSuper ? 'grupo-super' : '' ?>" role="tabpanel">
            <div class="cards-grid">
                <!-- Visível para ADMIN e SUPERADMIN -->
                <a href="usuarios.php" target="_blank" rel="noopener noreferrer"
                   class="menu-card <?= $__ehSuper ? 'admin-destaque' : '' ?>">
                    <span class="card-icone">👥</span>
                    <div class="card-info">
                        <span class="card-codigo">Admin</span>
                        <span class="card-titulo">Usuários</span>
                    </div>
                </a>

                <?php if ($__ehSuper): ?>
                    <a href="limpar_equipe.php" target="_blank" rel="noopener noreferrer"
                       class="menu-card admin-destaque">
                        <span class="card-icone">🗑️</span>
                        <div class="card-info">
                            <span class="card-codigo">Admin</span>
                            <span class="card-titulo">Excluir Equipe</span>
                        </div>
                    </a>

                    <a href="auditoria.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                        <span class="card-icone">📝</span>
                        <div class="card-info">
                            <span class="card-codigo">Superadmin</span>
                            <span class="card-titulo">Log de Auditoria</span>
                        </div>
                    </a>

                    <a href="backup.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                        <span class="card-icone">💾</span>
                        <div class="card-info">
                            <span class="card-codigo">Superadmin</span>
                            <span class="card-titulo">Backup do Banco</span>
                        </div>
                    </a>

                    <a href="configuracoes.php" target="_blank" rel="noopener noreferrer" class="menu-card">
                        <span class="card-icone">⚙️</span>
                        <div class="card-info">
                            <span class="card-codigo">Superadmin</span>
                            <span class="card-titulo">Configurações do Sistema</span>
                        </div>
                    </a>
                <?php endif; ?>
            </div>

            <?php if ($__ehSuper): ?>
            <!-- SUBSEÇÃO: FINANCEIRO (apenas superadmin) -->
            <div class="subsecao subsecao-financeiro">
                <h3 class="subsecao-titulo">💰 Financeiro</h3>
                <div class="cards-grid">
                    <a href="repasses_financeiros.php" target="_blank" rel="noopener noreferrer" class="menu-card card-financeiro">
                        <span class="card-icone">💰</span>
                        <div class="card-info">
                            <span class="card-codigo">F1 · Financeiro</span>
                            <span class="card-titulo">+Repasses Financeiros</span>
                        </div>
                    </a>

                    <a href="pagamentos_equipe.php" target="_blank" rel="noopener noreferrer" class="menu-card card-financeiro">
                        <span class="card-icone">📈</span>
                        <div class="card-info">
                            <span class="card-codigo">F2 · Financeiro</span>
                            <span class="card-titulo">+Financeiro Equipes</span>
                        </div>
                    </a>

                    <a href="relatorio_desempenho_fin.php" target="_blank" rel="noopener noreferrer" class="menu-card card-financeiro">
                        <span class="card-icone">📈</span>
                        <div class="card-info">
                            <span class="card-codigo">F3 · Financeiro</span>
                            <span class="card-titulo">Análise Financeira</span>
                        </div>
                    </a>
                </div>
            </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

    </div>
</main>

<footer class="rodape">
    <span class="autor">Valter Barreto</span>
    &middot;
    <span class="ano">2026</span>
    &middot;
    <span class="direitos">Todos os direitos reservados.</span>
</footer>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const botoes = document.querySelectorAll('.tab-btn');
    const paineis = document.querySelectorAll('.tab-pane');
    const STORAGE_KEY = 'eleicoes_pe_aba_ativa';

    function ativarAba(nomeAba) {
        const botaoAlvo = document.querySelector(`.tab-btn[data-tab="${nomeAba}"]`);
        const painelAlvo = document.getElementById(`tab-${nomeAba}`);

        if (!botaoAlvo || !painelAlvo) return;

        botoes.forEach(btn => {
            btn.classList.remove('active');
            btn.setAttribute('aria-selected', 'false');
        });
        paineis.forEach(pane => pane.classList.remove('active'));

        botaoAlvo.classList.add('active');
        botaoAlvo.setAttribute('aria-selected', 'true');
        painelAlvo.classList.add('active');

        try {
            localStorage.setItem(STORAGE_KEY, nomeAba);
        } catch (e) {}
    }

    botoes.forEach(btn => {
        btn.addEventListener('click', function () {
            ativarAba(this.dataset.tab);
        });
    });

    // Restaura a última aba visitada (se existir na tela atual)
    try {
        const salva = localStorage.getItem(STORAGE_KEY);
        if (salva) {
            ativarAba(salva);
        }
    } catch (e) {}
});
</script>

</body>
</html>