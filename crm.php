<?php
declare(strict_types=1);

session_start();

// =========================================================================
// CONFIGURAÇÃO OPCIONAL DE IA (Gemini API)
// Se deixar vazio, o sistema usa o gerador inteligente local em PHP.
// =========================================================================
define('GEMINI_API_KEY', getenv('GEMINI_API_KEY') ?: '');

// =========================================================================
// BANCO DE DADOS (SQLite local, o sistema roda de forma independente)
// =========================================================================
$dbPath = __DIR__ . '/primecasa.sqlite';

try {
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    die('Erro ao conectar ao banco SQLite: ' . htmlspecialchars($e->getMessage()));
}

// Cria tabelas se não existirem
$pdo->exec("
    CREATE TABLE IF NOT EXISTS imoveis (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        titulo TEXT NOT NULL,
        finalidade TEXT NOT NULL, -- comprar | alugar
        tipo TEXT NOT NULL,       -- apartamento | casa | comercial
        bairro TEXT NOT NULL,
        cidade TEXT NOT NULL,
        valor REAL NOT NULL,
        area_m2 INTEGER DEFAULT 0,
        quartos INTEGER DEFAULT 0,
        banheiros INTEGER DEFAULT 1,
        vagas INTEGER DEFAULT 0,
        imagem_url TEXT DEFAULT '',
        status TEXT NOT NULL DEFAULT 'Disponível', -- Disponível | Reservado | Fechado
        criado_em DATETIME DEFAULT CURRENT_TIMESTAMP
    );

    CREATE TABLE IF NOT EXISTS leads (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        nome TEXT NOT NULL,
        whatsapp TEXT NOT NULL,
        finalidade TEXT NOT NULL,
        tipo_imovel TEXT DEFAULT '',
        faixa_valor TEXT DEFAULT '',
        imovel_id INTEGER NULL,
        horario_visita TEXT DEFAULT '',
        etapa TEXT NOT NULL DEFAULT 'Novo', -- Novo | Em Atendimento | Visita Agendada | Proposta | Fechado
        origem TEXT DEFAULT 'Indicação',
        observacoes TEXT DEFAULT '',
        mensagem_ia TEXT DEFAULT '',
        criado_em DATETIME DEFAULT CURRENT_TIMESTAMP
    );
");

// Popula dados iniciais na primeira execução
$totalImoveis = (int) $pdo->query("SELECT COUNT(*) FROM imoveis")->fetchColumn();
if ($totalImoveis === 0) {
    $seedImoveis = [
        ['Apartamento Garden Contemporâneo', 'comprar', 'apartamento', 'Vila Nova', 'São Paulo', 540000, 78, 2, 2, 1, 'https://images.unsplash.com/photo-1545324418-cc1a3fa10c00?auto=format&fit=crop&w=900&q=80', 'Disponível'],
        ['Casa Térrea com Área Gourmet', 'comprar', 'casa', 'Portal dos Ipês', 'Campinas', 790000, 165, 3, 3, 2, 'https://images.unsplash.com/photo-1600585154340-be6161a56a0c?auto=format&fit=crop&w=900&q=80', 'Disponível'],
        ['Studio Mobiliado Próximo ao Metrô', 'alugar', 'apartamento', 'Pinheiros', 'São Paulo', 2650, 38, 1, 1, 0, 'https://images.unsplash.com/photo-1502672260266-1c1ef2d93688?auto=format&fit=crop&w=900&q=80', 'Disponível'],
        ['Casa Moderna em Condomínio Fechado', 'alugar', 'casa', 'Jardim Botânico', 'Ribeirão Preto', 4800, 210, 3, 4, 2, 'https://images.unsplash.com/photo-1512917774080-9991f1c4c750?auto=format&fit=crop&w=900&q=80', 'Disponível'],
        ['Conjunto Comercial Pronto para Uso', 'alugar', 'comercial', 'Centro Empresarial', 'Barueri', 3400, 95, 2, 2, 2, 'https://images.unsplash.com/photo-1497366216548-37526070297c?auto=format&fit=crop&w=900&q=80', 'Disponível'],
        ['Apartamento Compacto Oportunidade', 'comprar', 'apartamento', 'Vila Mariana', 'São Paulo', 329000, 48, 2, 1, 1, 'https://images.unsplash.com/photo-1560448204-e02f11c3d0e2?auto=format&fit=crop&w=900&q=80', 'Disponível'],
    ];

    $stmt = $pdo->prepare("
        INSERT INTO imoveis (titulo, finalidade, tipo, bairro, cidade, valor, area_m2, quartos, banheiros, vagas, imagem_url, status)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    foreach ($seedImoveis as $imovel) {
        $stmt->execute($imovel);
    }
}

$totalLeads = (int) $pdo->query("SELECT COUNT(*) FROM leads")->fetchColumn();
if ($totalLeads === 0) {
    $seedLeads = [
        ['Mariana Costa', '11999999999', 'comprar', 'apartamento', 'Até R$ 350 mil', 6, 'Amanhã às 14h', 'Visita Agendada', 'Site', 'Entrou em contato buscando 2 quartos na Vila Mariana.'],
        ['Rafael Mendes', '11999999999', 'comprar', 'casa', 'Acima de R$ 700 mil', 2, 'Sábado às 10h', 'Em Atendimento', 'Indicação', 'Quer financiar com entrada de 20%.'],
        ['Fernanda Alves', '11999999999', 'alugar', 'comercial', 'Acima de R$ 3.000', 5, '', 'Novo', 'Instagram', 'Precisa de sala para clínica/escritório com 2 vagas.'],
    ];

    $stmt = $pdo->prepare("
        INSERT INTO leads (nome, whatsapp, finalidade, tipo_imovel, faixa_valor, imovel_id, horario_visita, etapa, origem, observacoes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    foreach ($seedLeads as $lead) {
        $stmt->execute($lead);
    }
}

// =========================================================================
// FUNÇÕES AUXILIARES E ASSISTENTE DE IA
// =========================================================================
function e(?string $valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

function formatarMoeda(float $valor, string $finalidade): string
{
    $fmt = 'R$ ' . number_format($valor, 0, ',', '.');
    return $finalidade === 'alugar' ? $fmt . '/mês' : $fmt;
}

function gerarMensagemIA(array $lead, ?array $imovel): string
{
    $primeiroNome = explode(' ', trim($lead['nome']))[0] ?: 'Olá';
    $finalidadeTxt = $lead['finalidade'] === 'alugar' ? 'locação' : 'compra';
    $imovelNome = $imovel ? $imovel['titulo'] . ' (' . $imovel['bairro'] . ')' : ($lead['tipo_imovel'] ?: 'imóvel');
    $horario = $lead['horario_visita'] ? " no horário sugerido ({$lead['horario_visita']})" : '';

    if (GEMINI_API_KEY !== '' && function_exists('curl_init')) {
        $prompt = "Você é um corretor de imóveis consultivo da PrimeCasa Imóveis. "
            . "Escreva uma mensagem curta, cordial e persuasiva para enviar no WhatsApp ao cliente {$lead['nome']}. "
            . "Contexto: interesse em {$finalidadeTxt} de {$imovelNome}, faixa {$lead['faixa_valor']}. "
            . "Etapa atual: {$lead['etapa']}. Horário de visita: {$lead['horario_visita']}. "
            . "Observações: {$lead['observacoes']}. "
            . "Finalize convidando para confirmar o próximo passo. Máximo de 3 frases, sem markdown.";

        $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent?key=' . urlencode(GEMINI_API_KEY);
        $payload = json_encode([
            'contents' => [['parts' => [['text' => $prompt]]]]
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => $payload,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        if ($resp && $code >= 200 && $code < 300) {
            $json = json_decode($resp, true);
            $texto = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
            if (trim($texto) !== '') {
                return trim($texto);
            }
        }
    }

    // Fallback inteligente em PHP (funciona 100% offline/sem chave)
    if ($lead['etapa'] === 'Visita Agendada') {
        return "Olá, {$primeiroNome}! Tudo bem? Aqui é da PrimeCasa Imóveis. Passando para confirmar sua visita ao {$imovelNome}{$horario}. Posso manter esse horário reservado para você?";
    }
    if ($lead['etapa'] === 'Proposta') {
        return "Olá, {$primeiroNome}! Temos novidades sobre a sua proposta para {$imovelNome}. Podemos falar rapidinho por aqui para alinhar os próximos passos?";
    }
    return "Olá, {$primeiroNome}! Vi que você demonstrou interesse em {$finalidadeTxt} ({$imovelNome}, faixa {$lead['faixa_valor']}). Separei algumas opções alinhadas ao seu perfil — prefere agendar uma visita ou receber uma simulação de condições?";
}

// =========================================================================
// PROCESSAMENTO DE AÇÕES (POST)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';

    if ($acao === 'salvar_imovel') {
        $stmt = $pdo->prepare("
            INSERT INTO imoveis (titulo, finalidade, tipo, bairro, cidade, valor, area_m2, quartos, banheiros, vagas, imagem_url, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $img = trim($_POST['imagem_url'] ?? '');
        if ($img === '') {
            $img = 'https://images.unsplash.com/photo-1600585154340-be6161a56a0c?auto=format&fit=crop&w=900&q=80';
        }
        $stmt->execute([
            trim($_POST['titulo']),
            $_POST['finalidade'],
            $_POST['tipo'],
            trim($_POST['bairro']),
            trim($_POST['cidade']),
            (float) $_POST['valor'],
            (int) $_POST['area_m2'],
            (int) $_POST['quartos'],
            (int) $_POST['banheiros'],
            (int) $_POST['vagas'],
            $img,
            $_POST['status'] ?? 'Disponível',
        ]);
        $_SESSION['flash'] = 'Imóvel cadastrado com sucesso!';
        header('Location: crm.php?aba=imoveis');
        exit;
    }

    if ($acao === 'status_imovel') {
        $stmt = $pdo->prepare("UPDATE imoveis SET status = ? WHERE id = ?");
        $stmt->execute([$_POST['status'], (int) $_POST['id']]);
        $_SESSION['flash'] = 'Status do imóvel atualizado.';
        header('Location: crm.php?aba=imoveis');
        exit;
    }

    if ($acao === 'excluir_imovel') {
        $stmt = $pdo->prepare("DELETE FROM imoveis WHERE id = ?");
        $stmt->execute([(int) $_POST['id']]);
        $_SESSION['flash'] = 'Imóvel removido.';
        header('Location: crm.php?aba=imoveis');
        exit;
    }

    if ($acao === 'salvar_lead') {
        $imovelId = !empty($_POST['imovel_id']) ? (int) $_POST['imovel_id'] : null;
        $stmt = $pdo->prepare("
            INSERT INTO leads (nome, whatsapp, finalidade, tipo_imovel, faixa_valor, imovel_id, horario_visita, etapa, origem, observacoes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            trim($_POST['nome']),
            preg_replace('/\D+/', '', $_POST['whatsapp']),
            $_POST['finalidade'],
            $_POST['tipo_imovel'] ?? '',
            $_POST['faixa_valor'] ?? '',
            $imovelId,
            trim($_POST['horario_visita'] ?? ''),
            $_POST['etapa'] ?? 'Novo',
            $_POST['origem'] ?? 'Indicação',
            trim($_POST['observacoes'] ?? ''),
        ]);
        $_SESSION['flash'] = 'Lead adicionado ao pipeline!';
        header('Location: crm.php?aba=leads');
        exit;
    }

    if ($acao === 'atualizar_etapa') {
        $stmt = $pdo->prepare("UPDATE leads SET etapa = ? WHERE id = ?");
        $stmt->execute([$_POST['etapa'], (int) $_POST['id']]);
        $_SESSION['flash'] = 'Etapa do lead atualizada.';
        header('Location: crm.php?aba=leads');
        exit;
    }

    if ($acao === 'gerar_ia') {
        $id = (int) $_POST['id'];
        $lead = $pdo->prepare("SELECT * FROM leads WHERE id = ?");
        $lead->execute([$id]);
        $leadData = $lead->fetch();

        if ($leadData) {
            $imovelData = null;
            if (!empty($leadData['imovel_id'])) {
                $stImovel = $pdo->prepare("SELECT * FROM imoveis WHERE id = ?");
                $stImovel->execute([$leadData['imovel_id']]);
                $imovelData = $stImovel->fetch() ?: null;
            }
            $msg = gerarMensagemIA($leadData, $imovelData);
            $upd = $pdo->prepare("UPDATE leads SET mensagem_ia = ? WHERE id = ?");
            $upd->execute([$msg, $id]);
            $_SESSION['flash'] = 'Mensagem personalizada gerada pela IA!';
        }
        header('Location: crm.php?aba=leads');
        exit;
    }

    if ($acao === 'excluir_lead') {
        $stmt = $pdo->prepare("DELETE FROM leads WHERE id = ?");
        $stmt->execute([(int) $_POST['id']]);
        $_SESSION['flash'] = 'Lead removido.';
        header('Location: crm.php?aba=leads');
        exit;
    }
}

// =========================================================================
// CONSULTAS PARA EXIBIÇÃO
// =========================================================================
$aba = $_GET['aba'] ?? 'leads';
$filtroEtapa = $_GET['etapa'] ?? '';

$imoveis = $pdo->query("SELECT * FROM imoveis ORDER BY id DESC")->fetchAll();
$imoveisPorId = [];
foreach ($imoveis as $im) {
    $imoveisPorId[$im['id']] = $im;
}

if ($filtroEtapa !== '') {
    $stLeads = $pdo->prepare("SELECT * FROM leads WHERE etapa = ? ORDER BY id DESC");
    $stLeads->execute([$filtroEtapa]);
    $leads = $stLeads->fetchAll();
} else {
    $leads = $pdo->query("SELECT * FROM leads ORDER BY id DESC")->fetchAll();
}

$qtdDisponiveis = (int) $pdo->query("SELECT COUNT(*) FROM imoveis WHERE status = 'Disponível'")->fetchColumn();
$qtdLeads = (int) $pdo->query("SELECT COUNT(*) FROM leads")->fetchColumn();
$qtdVisitas = (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE etapa = 'Visita Agendada'")->fetchColumn();
$qtdFechados = (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE etapa = 'Fechado'")->fetchColumn();

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$etapas = ['Novo', 'Em Atendimento', 'Visita Agendada', 'Proposta', 'Fechado'];
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>CRM do Corretor | PrimeCasa Imóveis</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <style>
    :root {
      --navy: #0f172a;
      --slate: #475569;
      --muted: #64748b;
      --bg: #f1f5f9;
      --white: #ffffff;
      --border: #e2e8f0;
      --emerald: #10b981;
      --emerald-dark: #059669;
      --amber: #d97706;
      --danger: #ef4444;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: "Plus Jakarta Sans", sans-serif; background: var(--bg); color: var(--navy); line-height: 1.5; }
    a { text-decoration: none; color: inherit; }
    .container { width: min(1240px, 94%); margin: 0 auto; }

    /* Topbar */
    .topbar { background: var(--navy); color: var(--white); padding: 16px 0; }
    .topbar-inner { display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; }
    .brand { display: flex; align-items: center; gap: 10px; font-weight: 800; font-size: 1.15rem; }
    .brand-badge { width: 34px; height: 34px; border-radius: 9px; background: var(--emerald); display: grid; place-items: center; font-size: 0.9rem; }
    .nav-pills { display: flex; gap: 10px; flex-wrap: wrap; }
    .pill { padding: 8px 14px; border-radius: 10px; font-size: 0.88rem; font-weight: 700; background: rgba(255,255,255,0.1); color: #e2e8f0; }
    .pill:hover, .pill.active { background: var(--emerald); color: var(--white); }

    /* Stats */
    .stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; margin: 24px 0; }
    .stat-card { background: var(--white); border: 1px solid var(--border); border-radius: 16px; padding: 18px 20px; }
    .stat-card span { font-size: 0.82rem; font-weight: 700; color: var(--muted); text-transform: uppercase; }
    .stat-card strong { display: block; font-size: 1.9rem; font-weight: 800; margin-top: 4px; }

    /* Tabs */
    .tabs { display: flex; gap: 10px; margin-bottom: 20px; }
    .tab-btn { padding: 11px 20px; border-radius: 12px; font-weight: 700; background: var(--white); border: 1px solid var(--border); color: var(--slate); }
    .tab-btn.active { background: var(--navy); color: var(--white); border-color: var(--navy); }

    /* Alert */
    .flash { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 12px 18px; border-radius: 12px; margin-bottom: 18px; font-weight: 600; }

    /* Layout Grid */
    .grid-2 { display: grid; grid-template-columns: 360px 1fr; gap: 22px; align-items: start; }
    .panel { background: var(--white); border: 1px solid var(--border); border-radius: 18px; padding: 22px; }
    .panel h2 { font-size: 1.15rem; margin-bottom: 16px; }

    .form-grid { display: grid; gap: 12px; }
    .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    label { display: block; font-size: 0.78rem; font-weight: 700; color: var(--muted); text-transform: uppercase; margin-bottom: 4px; }
    input, select, textarea {
      width: 100%; padding: 10px 12px; border: 1px solid var(--border); border-radius: 10px;
      font-family: inherit; font-size: 0.92rem; background: #f8fafc;
    }
    textarea { min-height: 74px; resize: vertical; }

    .btn {
      display: inline-flex; align-items: center; justify-content: center; gap: 6px;
      padding: 10px 15px; border-radius: 10px; font-weight: 700; font-size: 0.86rem;
      border: 1px solid transparent; cursor: pointer;
    }
    .btn-primary { background: var(--navy); color: var(--white); }
    .btn-emerald { background: var(--emerald); color: var(--white); }
    .btn-outline { background: var(--white); border-color: var(--border); color: var(--navy); }
    .btn-danger { background: #fee2e2; color: #b91c1c; }

    /* Lead Cards */
    .filter-bar { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 16px; }
    .filter-chip { padding: 6px 12px; border-radius: 999px; font-size: 0.82rem; font-weight: 700; background: #e2e8f0; color: var(--slate); }
    .filter-chip.active { background: var(--navy); color: var(--white); }

    .cards-list { display: grid; gap: 14px; }
    .lead-card { border: 1px solid var(--border); border-radius: 14px; padding: 16px; background: #fcfcfd; }
    .lead-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; }
    .lead-name { font-size: 1.05rem; font-weight: 800; }
    .lead-meta { font-size: 0.85rem; color: var(--slate); margin-top: 4px; }
    .badge { display: inline-block; padding: 4px 10px; border-radius: 999px; font-size: 0.76rem; font-weight: 800; background: #e2e8f0; color: var(--navy); }
    .badge-visita { background: #fef3c7; color: #92400e; }
    .badge-fechado { background: #d1fae5; color: #065f46; }

    .ai-box {
      margin-top: 12px; padding: 12px; border-radius: 12px; background: #ecfdf5; border: 1px solid #a7f3d0; font-size: 0.88rem;
    }
    .lead-actions { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-top: 12px; }

    /* Property Table / Grid */
    .prop-item { display: flex; gap: 14px; border: 1px solid var(--border); border-radius: 14px; padding: 14px; align-items: center; flex-wrap: wrap; }
    .prop-thumb { width: 96px; height: 74px; object-fit: cover; border-radius: 10px; background: #e2e8f0; }
    .prop-info { flex: 1; min-width: 220px; }
    .prop-info h3 { font-size: 1rem; }
    .prop-info p { font-size: 0.85rem; color: var(--slate); }

    @media (max-width: 960px) {
      .stats { grid-template-columns: repeat(2, 1fr); }
      .grid-2 { grid-template-columns: 1fr; }
    }
  </style>
</head>
<body>

  <header class="topbar">
    <div class="container topbar-inner">
      <div class="brand">
        <span class="brand-badge">PC</span>
        <span>CRM do Corretor — PrimeCasa</span>
      </div>
      <div class="nav-pills">
        <a href="crm.php?aba=leads" class="pill <?= $aba === 'leads' ? 'active' : '' ?>">Leads &amp; Visitas</a>
        <a href="crm.php?aba=imoveis" class="pill <?= $aba === 'imoveis' ? 'active' : '' ?>">Imóveis</a>
      </div>
    </div>
  </header>

  <main class="container" style="padding: 10px 0 50px;">
    <section class="stats">
      <div class="stat-card"><span>Imóveis Disponíveis</span><strong><?= $qtdDisponiveis ?></strong></div>
      <div class="stat-card"><span>Total de Leads</span><strong><?= $qtdLeads ?></strong></div>
      <div class="stat-card"><span>Visitas Agendadas</span><strong><?= $qtdVisitas ?></strong></div>
      <div class="stat-card"><span>Negócios Fechados</span><strong><?= $qtdFechados ?></strong></div>
    </section>

    <?php if ($flash): ?>
      <div class="flash"><?= e($flash) ?></div>
    <?php endif; ?>

    <div class="tabs">
      <a href="crm.php?aba=leads" class="tab-btn <?= $aba === 'leads' ? 'active' : '' ?>">📋 Pipeline de Leads</a>
      <a href="crm.php?aba=imoveis" class="tab-btn <?= $aba === 'imoveis' ? 'active' : '' ?>">🏠 Gestão de Imóveis</a>
    </div>

    <?php if ($aba === 'leads'): ?>
      <div class="grid-2">
        <!-- Novo Lead -->
        <aside class="panel">
          <h2>+ Registrar Novo Lead</h2>
          <form method="POST" class="form-grid">
            <input type="hidden" name="acao" value="salvar_lead" />
            <div>
              <label>Nome do cliente</label>
              <input type="text" name="nome" required placeholder="Ex: João Silva" />
            </div>
            <div>
              <label>WhatsApp (com DDD)</label>
              <input type="text" name="whatsapp" required placeholder="11999999999" />
            </div>
            <div class="form-row">
              <div>
                <label>Finalidade</label>
                <select name="finalidade">
                  <option value="comprar">Comprar</option>
                  <option value="alugar">Alugar</option>
                </select>
              </div>
              <div>
                <label>Tipo</label>
                <select name="tipo_imovel">
                  <option value="apartamento">Apartamento</option>
                  <option value="casa">Casa</option>
                  <option value="comercial">Comercial / Terreno</option>
                </select>
              </div>
            </div>
            <div>
              <label>Faixa de valor</label>
              <input type="text" name="faixa_valor" placeholder="Ex: Até R$ 350 mil" />
            </div>
            <div>
              <label>Imóvel de interesse</label>
              <select name="imovel_id">
                <option value="">— Ainda não definido —</option>
                <?php foreach ($imoveis as $im): ?>
                  <option value="<?= (int) $im['id'] ?>"><?= e($im['titulo']) ?> (<?= e($im['bairro']) ?>)</option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-row">
              <div>
                <label>Horário da visita</label>
                <input type="text" name="horario_visita" placeholder="Ex: Qui 15h" />
              </div>
              <div>
                <label>Origem</label>
                <select name="origem">
                  <option value="Indicação">Indicação</option>
                  <option value="Site">Site</option>
                  <option value="Instagram">Instagram</option>
                  <option value="Plantão / Balcão">Plantão / Balcão</option>
                  <option value="Outro">Outro</option>
                </select>
              </div>
            </div>
            <div>
              <label>Etapa inicial</label>
              <select name="etapa">
                <?php foreach ($etapas as $et): ?>
                  <option value="<?= e($et) ?>"><?= e($et) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label>Observações</label>
              <textarea name="observacoes" placeholder="Resumo do atendimento..."></textarea>
            </div>
            <button type="submit" class="btn btn-emerald">Salvar Lead no CRM</button>
          </form>
        </aside>

        <!-- Lista de Leads -->
        <section class="panel">
          <h2>Leads &amp; Atendimentos (<?= count($leads) ?>)</h2>
          <div class="filter-bar">
            <a href="crm.php?aba=leads" class="filter-chip <?= $filtroEtapa === '' ? 'active' : '' ?>">Todos</a>
            <?php foreach ($etapas as $et): ?>
              <a href="crm.php?aba=leads&etapa=<?= urlencode($et) ?>" class="filter-chip <?= $filtroEtapa === $et ? 'active' : '' ?>"><?= e($et) ?></a>
            <?php endforeach; ?>
          </div>

          <div class="cards-list">
            <?php foreach ($leads as $lead): ?>
              <?php
                $imRef = (!empty($lead['imovel_id']) && isset($imoveisPorId[$lead['imovel_id']])) ? $imoveisPorId[$lead['imovel_id']] : null;
                $badgeClass = $lead['etapa'] === 'Visita Agendada' ? 'badge-visita' : ($lead['etapa'] === 'Fechado' ? 'badge-fechado' : '');
                $waNumero = preg_replace('/\D+/', '', $lead['whatsapp']);
                if (strlen($waNumero) <= 11) {
                    $waNumero = '55' . $waNumero;
                }
                $waMsg = $lead['mensagem_ia'] ?: "Olá {$lead['nome']}, tudo bem? Aqui é da PrimeCasa Imóveis!";
              ?>
              <article class="lead-card">
                <div class="lead-top">
                  <div>
                    <div class="lead-name"><?= e($lead['nome']) ?> <span style="font-weight: 500; color: var(--muted); font-size: 0.86rem;">• <?= e($lead['whatsapp']) ?></span></div>
                    <div class="lead-meta">
                      <strong><?= strtoupper(e($lead['finalidade'])) ?></strong>
                      <?= $lead['tipo_imovel'] ? ' • ' . ucfirst(e($lead['tipo_imovel'])) : '' ?>
                      <?= $lead['faixa_valor'] ? ' • ' . e($lead['faixa_valor']) : '' ?>
                      <?= $imRef ? ' • Imóvel: <strong>' . e($imRef['titulo']) . '</strong>' : '' ?>
                    </div>
                    <div class="lead-meta">
                      Origem: <?= e($lead['origem']) ?>
                      <?= $lead['horario_visita'] ? ' • Visita: <strong>' . e($lead['horario_visita']) . '</strong>' : '' ?>
                    </div>
                    <?php if ($lead['observacoes']): ?>
                      <div class="lead-meta" style="margin-top: 6px;">📝 <?= e($lead['observacoes']) ?></div>
                    <?php endif; ?>
                  </div>
                  <span class="badge <?= $badgeClass ?>"><?= e($lead['etapa']) ?></span>
                </div>

                <?php if (!empty($lead['mensagem_ia'])): ?>
                  <div class="ai-box">
                    <strong>✨ Sugestão da IA para WhatsApp:</strong><br />
                    <span><?= e($lead['mensagem_ia']) ?></span>
                  </div>
                <?php endif; ?>

                <div class="lead-actions">
                  <form method="POST" style="display: flex; gap: 6px; align-items: center;">
                    <input type="hidden" name="acao" value="atualizar_etapa" />
                    <input type="hidden" name="id" value="<?= (int) $lead['id'] ?>" />
                    <select name="etapa" onchange="this.form.submit()" style="width: auto; padding: 7px 10px; font-size: 0.82rem;">
                      <?php foreach ($etapas as $et): ?>
                        <option value="<?= e($et) ?>" <?= $lead['etapa'] === $et ? 'selected' : '' ?>><?= e($et) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </form>

                  <form method="POST">
                    <input type="hidden" name="acao" value="gerar_ia" />
                    <input type="hidden" name="id" value="<?= (int) $lead['id'] ?>" />
                    <button type="submit" class="btn btn-primary">✨ Gerar Abordagem IA</button>
                  </form>

                  <a href="https://wa.me/<?= e($waNumero) ?>?text=<?= urlencode($waMsg) ?>" target="_blank" class="btn btn-emerald">
                    Responder WhatsApp
                  </a>

                  <form method="POST" onsubmit="return confirm('Remover este lead?');">
                    <input type="hidden" name="acao" value="excluir_lead" />
                    <input type="hidden" name="id" value="<?= (int) $lead['id'] ?>" />
                    <button type="submit" class="btn btn-danger">Excluir</button>
                  </form>
                </div>
              </article>
            <?php endforeach; ?>
          </div>
        </section>
      </div>
    <?php else: ?>
      <div class="grid-2">
        <!-- Novo Imóvel -->
        <aside class="panel">
          <h2>+ Cadastrar Imóvel</h2>
          <form method="POST" class="form-grid">
            <input type="hidden" name="acao" value="salvar_imovel" />
            <div>
              <label>Título do anúncio</label>
              <input type="text" name="titulo" required placeholder="Ex: Apartamento 2 Quartos" />
            </div>
            <div class="form-row">
              <div>
                <label>Finalidade</label>
                <select name="finalidade">
                  <option value="comprar">Comprar</option>
                  <option value="alugar">Alugar</option>
                </select>
              </div>
              <div>
                <label>Tipo</label>
                <select name="tipo">
                  <option value="apartamento">Apartamento</option>
                  <option value="casa">Casa</option>
                  <option value="comercial">Comercial / Terreno</option>
                </select>
              </div>
            </div>
            <div class="form-row">
              <div>
                <label>Bairro</label>
                <input type="text" name="bairro" required placeholder="Vila Mariana" />
              </div>
              <div>
                <label>Cidade</label>
                <input type="text" name="cidade" required placeholder="São Paulo" />
              </div>
            </div>
            <div class="form-row">
              <div>
                <label>Valor (R$)</label>
                <input type="number" name="valor" step="0.01" required placeholder="450000" />
              </div>
              <div>
                <label>Área (m²)</label>
                <input type="number" name="area_m2" value="65" />
              </div>
            </div>
            <div class="form-row">
              <div>
                <label>Quartos</label>
                <input type="number" name="quartos" value="2" />
              </div>
              <div>
                <label>Banheiros</label>
                <input type="number" name="banheiros" value="1" />
              </div>
            </div>
            <div class="form-row">
              <div>
                <label>Vagas</label>
                <input type="number" name="vagas" value="1" />
              </div>
              <div>
                <label>Status</label>
                <select name="status">
                  <option value="Disponível">Disponível</option>
                  <option value="Reservado">Reservado</option>
                  <option value="Fechado">Fechado</option>
                </select>
              </div>
            </div>
            <div>
              <label>URL da foto (opcional)</label>
              <input type="url" name="imagem_url" placeholder="https://..." />
            </div>
            <button type="submit" class="btn btn-emerald">Cadastrar Imóvel</button>
          </form>
        </aside>

        <!-- Lista de Imóveis -->
        <section class="panel">
          <h2>Imóveis Cadastrados (<?= count($imoveis) ?>)</h2>
          <div class="cards-list">
            <?php foreach ($imoveis as $im): ?>
              <article class="prop-item">
                <img src="<?= e($im['imagem_url']) ?>" alt="<?= e($im['titulo']) ?>" class="prop-thumb" />
                <div class="prop-info">
                  <h3><?= e($im['titulo']) ?></h3>
                  <p>
                    <?= strtoupper(e($im['finalidade'])) ?> • <?= ucfirst(e($im['tipo'])) ?> • <?= e($im['bairro']) ?>, <?= e($im['cidade']) ?>
                  </p>
                  <p>
                    <strong><?= formatarMoeda((float) $im['valor'], $im['finalidade']) ?></strong> • <?= (int) $im['area_m2'] ?> m² • <?= (int) $im['quartos'] ?> quartos
                  </p>
                </div>
                <div style="display: flex; gap: 8px; align-items: center;">
                  <form method="POST">
                    <input type="hidden" name="acao" value="status_imovel" />
                    <input type="hidden" name="id" value="<?= (int) $im['id'] ?>" />
                    <select name="status" onchange="this.form.submit()" style="width: auto; font-size: 0.82rem;">
                      <?php foreach (['Disponível', 'Reservado', 'Fechado'] as $st): ?>
                        <option value="<?= $st ?>" <?= $im['status'] === $st ? 'selected' : '' ?>><?= $st ?></option>
                      <?php endforeach; ?>
                    </select>
                  </form>
                  <form method="POST" onsubmit="return confirm('Excluir este imóvel?');">
                    <input type="hidden" name="acao" value="excluir_imovel" />
                    <input type="hidden" name="id" value="<?= (int) $im['id'] ?>" />
                    <button type="submit" class="btn btn-danger">Excluir</button>
                  </form>
                </div>
              </article>
            <?php endforeach; ?>
          </div>
        </section>
      </div>
    <?php endif; ?>
  </main>

</body>
</html>
