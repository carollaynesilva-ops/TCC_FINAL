<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../config/config.php';

if (empty($_SESSION['usuario_id'])) {
    header('Location: ../login.php');
    exit;
}

$usuarioId = (int) $_SESSION['usuario_id'];

$stmt = $pdo->prepare("SELECT id, nome, serie FROM usuarios WHERE id = ? LIMIT 1");
$stmt->execute([$usuarioId]);
$usuario = $stmt->fetch();

if (!$usuario) {
    session_destroy();
    header('Location: ../login.php');
    exit;
}

$serie = (int) ($usuario['serie'] ?? 6);
if (!in_array($serie, [6, 7, 8, 9], true)) {
    $serie = 6;
}

$jogoStmt = $pdo->prepare("SELECT id, nome FROM jogos WHERE nome = 'Queimada Matemática' AND ativo = 1 LIMIT 1");
$jogoStmt->execute();
$jogo = $jogoStmt->fetch();

if (!$jogo) {
    http_response_code(500);
    exit('O jogo Queimada Matemática ainda não foi cadastrado. Importe o arquivo SQL de cadastro primeiro.');
}
$jogoId = (int) $jogo['id'];

$dificuldades = ['facil', 'medio', 'dificil'];
$dificuldade = strtolower((string) ($_GET['dificuldade'] ?? 'medio'));
$dificuldade = in_array($dificuldade, $dificuldades, true) ? $dificuldade : 'medio';

$faseStmt = $pdo->prepare("
    SELECT id, nome, nivel_dificuldade
    FROM fases
    WHERE jogo_id = ? AND serie = ? AND nivel_dificuldade = ?
    ORDER BY numero
    LIMIT 1
");
$faseStmt->execute([$jogoId, $serie, $dificuldade]);
$fase = $faseStmt->fetch();

$questoes = [];
if ($fase) {
    $qStmt = $pdo->prepare("
        SELECT q.id, q.pergunta AS enunciado, q.resposta_correta,
               q.explicacao, q.pontuacao, f.nivel_dificuldade AS dificuldade
        FROM questoes q
        INNER JOIN fases f ON f.id = q.fase_id
        WHERE q.fase_id = ?
        ORDER BY q.id
    ");
    $qStmt->execute([(int) $fase['id']]);
    $questoesBanco = $qStmt->fetchAll();

    $altStmt = $pdo->prepare("
        SELECT texto, correta
        FROM alternativas
        WHERE questao_id = ?
        ORDER BY id
        LIMIT 4
    ");

    foreach ($questoesBanco as $q) {
        $altStmt->execute([(int) $q['id']]);
        $alternativasBanco = $altStmt->fetchAll();

        if (count($alternativasBanco) < 2) {
            continue;
        }

        $letras = ['A', 'B', 'C', 'D'];
        $alternativas = [];
        $letraCorreta = null;

        foreach ($alternativasBanco as $i => $alt) {
            $letra = $letras[$i];
            $alternativas[$letra] = $alt['texto'];
            if ((int) $alt['correta'] === 1) {
                $letraCorreta = $letra;
            }
        }

        if ($letraCorreta === null) {
            continue;
        }

        $questoes[] = [
            'id' => (int) $q['id'],
            'enunciado' => $q['enunciado'],
            'resposta_correta' => $letraCorreta,
            'explicacao' => $q['explicacao'],
            'pontuacao' => (int) $q['pontuacao'],
            'dificuldade' => $q['dificuldade'],
            'alternativa_a' => $alternativas['A'] ?? '',
            'alternativa_b' => $alternativas['B'] ?? '',
            'alternativa_c' => $alternativas['C'] ?? '',
            'alternativa_d' => $alternativas['D'] ?? '',
        ];
    }
}

shuffle($questoes);
$questoes = array_slice($questoes, 0, 10);

/*
 * Endpoint interno: grava o resumo e as respostas nas tabelas existentes
 * do MathRun. Não depende da API antiga do MathPower.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $corpoJson = json_decode(file_get_contents('php://input'), true);
    if (is_array($corpoJson) && ($corpoJson['acao'] ?? '') === 'salvar_partida') {
        header('Content-Type: application/json; charset=utf-8');

        try {
            $dados = $corpoJson;
            if (!is_array($dados)) {
                throw new RuntimeException('Dados da partida inválidos.');
            }

            $faseId = (int) ($dados['fase_id'] ?? 0);
            $pontuacao = max(0, (int) ($dados['pontuacao'] ?? 0));
            $acertos = max(0, (int) ($dados['acertos'] ?? 0));
            $erros = max(0, (int) ($dados['erros'] ?? 0));
            $xpGanho = max(0, (int) ($dados['xp_ganho'] ?? 0));
            $respostas = $dados['respostas'] ?? [];
            $pontosAzul = max(0, (int) ($dados['pontos_times']['azul'] ?? 0));
            $pontosVermelho = max(0, (int) ($dados['pontos_times']['vermelho'] ?? 0));
            $timeEliminado = $dados['time_eliminado_final'] ?? null;
            if (!in_array($timeEliminado, [null, 'azul', 'vermelho'], true)) {
                throw new RuntimeException('Resultado final da partida inválido.');
            }
            $houveVitoria = $timeEliminado !== null
                || $pontosAzul !== $pontosVermelho;

            $validarFase = $pdo->prepare("SELECT id FROM fases WHERE id = ? AND jogo_id = ? AND serie = ? LIMIT 1");
            $validarFase->execute([$faseId, $jogoId, $serie]);
            if (!$validarFase->fetchColumn()) {
                throw new RuntimeException('A fase enviada não pertence a este jogo ou à sua série.');
            }

            if (!is_array($respostas)) {
                throw new RuntimeException('Lista de respostas inválida.');
            }

            $pdo->beginTransaction();

            $historico = $pdo->prepare("
            INSERT INTO historico_partidas (usuario_id, jogo_id, fase_id, pontuacao, acertos, erros, dicas_usadas)
            VALUES (?, ?, ?, ?, ?, ?, 0)
        ");
            $historico->execute([$usuarioId, $jogoId, $faseId, $pontuacao, $acertos, $erros]);
            $partidaId = (int) $pdo->lastInsertId();

            $salvarResposta = $pdo->prepare("
            INSERT INTO respostas_usuario
                (usuario_id, questao_id, partida_id, resposta, correta, tempo_resposta, usou_dica)
            VALUES (?, ?, ?, ?, ?, ?, 0)
        ");

            foreach ($respostas as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $questaoId = (int) ($r['questao_id'] ?? 0);
                $resposta = mb_substr((string) ($r['resposta'] ?? 'Sem resposta'), 0, 255);
                $correta = !empty($r['correta']) ? 1 : 0;
                $tempoResposta = max(0, (int) ($r['tempo_resposta'] ?? 0));

                $confereQuestao = $pdo->prepare("SELECT id FROM questoes WHERE id = ? AND fase_id = ? LIMIT 1");
                $confereQuestao->execute([$questaoId, $faseId]);
                if ($confereQuestao->fetchColumn()) {
                    $salvarResposta->execute([$usuarioId, $questaoId, $partidaId, $resposta, $correta, $tempoResposta]);
                }
            }

            $progresso = $pdo->prepare("
            INSERT INTO progresso_usuario
                (usuario_id, fase_id, concluida, pontuacao, tentativas, melhor_pontuacao, data_conclusao)
            VALUES (?, ?, 1, ?, 1, ?, NOW())
            ON DUPLICATE KEY UPDATE
                concluida = 1,
                pontuacao = VALUES(pontuacao),
                tentativas = tentativas + 1,
                melhor_pontuacao = GREATEST(melhor_pontuacao, VALUES(melhor_pontuacao)),
                data_conclusao = NOW()
        ");
            $progresso->execute([$usuarioId, $faseId, $pontuacao, $pontuacao]);

            $atualizarUsuario = $pdo->prepare("
            UPDATE usuarios
            SET xp = COALESCE(xp, 0) + ?, pontuacao_total = COALESCE(pontuacao_total, 0) + ?
            WHERE id = ?
        ");
            $atualizarUsuario->execute([$xpGanho, $pontuacao, $usuarioId]);

            $medalhaDesbloqueada = false;
            if ($houveVitoria) {
                $medalhaStmt = $pdo->prepare("SELECT id FROM medalhas WHERE nome = 'Queimada Campeã' LIMIT 1");
                $medalhaStmt->execute();
                $medalhaId = (int) $medalhaStmt->fetchColumn();
                if ($medalhaId > 0) {
                    $desbloquear = $pdo->prepare('INSERT IGNORE INTO usuario_medalhas (usuario_id, medalha_id) VALUES (?, ?)');
                    $desbloquear->execute([$usuarioId, $medalhaId]);
                    $medalhaDesbloqueada = $desbloquear->rowCount() > 0;
                }
            }

            $pdo->commit();

            echo json_encode([
                'success' => true,
                'message' => 'Partida salva com sucesso.',
                'medalha_desbloqueada' => $medalhaDesbloqueada
            ], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }
}

function h($valor): string
{
    return htmlspecialchars((string) $valor, ENT_QUOTES, 'UTF-8');
}

$pageTitle = 'Queimada Matemática | MathRun';
?>
<!DOCTYPE html>
<html lang="pt-BR">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h($pageTitle) ?></title>

    <link rel="stylesheet" href="../assets/css/jogos.css">
    <style>
        .game-shell {
            max-width: 1100px;
            margin: 32px auto;
            padding: 20px
        }

        .card-glass {
            background: var(--card-bg, #fff);
            border: 1px solid rgba(150, 100, 130, .18);
            border-radius: 18px;
            padding: 22px;
            box-shadow: 0 8px 28px rgba(50, 30, 50, .07);
            margin-bottom: 20px
        }

        .setup-players {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
            margin: 22px 0
        }

        .setup-player-field {
            display: grid;
            gap: 6px;
            font-size: .9rem
        }

        .setup-player-field input,
        .answer-input-row input {
            width: 100%;
            padding: 11px 13px;
            border: 1px solid #d9cbd3;
            border-radius: 10px
        }

        .setup-actions,
        .answer-input-row {
            display: flex;
            gap: 10px;
            flex-wrap: wrap
        }

        .setup-preview {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            margin: 14px 0
        }

        .setup-team {
            padding: 12px;
            border-radius: 12px;
            background: #f8f2f6;
            display: grid;
            gap: 5px
        }

        .game-header {
            display: grid;
            grid-template-columns: repeat(6, 1fr);
            gap: 10px
        }

        .hud-item {
            display: grid;
            text-align: center;
            gap: 4px
        }

        .hud-item span,
        .hud-item strong {
            display: block
        }

        .game-area {
            display: none
        }

        .game-area.ativo {
            display: block
        }

        .question-box {
            text-align: center;
            padding: 18px
        }

        .question-box h2 {
            font-size: clamp(1.2rem, 3vw, 1.8rem)
        }

        .answer-options {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
            margin: 18px 0
        }

        .answer-option {
            display: flex;
            gap: 12px;
            align-items: center;
            padding: 12px;
            border: 1px solid #e4d8df;
            border-radius: 12px
        }

        .answer-option strong {
            background: #f5e5ee;
            border-radius: 50%;
            width: 30px;
            height: 30px;
            display: grid;
            place-items: center
        }

        .answer-form label {
            display: block;
            margin-bottom: 8px
        }

        .answer-input-row input {
            flex: 1;
            min-width: 180px
        }

        .quadra {
            display: grid;
            grid-template-columns: 1fr auto 1fr;
            gap: 18px;
            margin-top: 22px;
            align-items: center
        }

        .time-panel {
            border: 1px solid #e5dce1;
            border-radius: 14px;
            padding: 14px
        }

        .time-heading {
            display: flex;
            gap: 10px;
            align-items: center;
            margin-bottom: 12px
        }

        .team-dot {
            width: 12px;
            height: 12px;
            border-radius: 50%;
            background: #4386d8
        }

        .time-vermelho .team-dot {
            background: #df6565
        }

        .jogadores {
            display: grid;
            gap: 8px
        }

        .personagem {
            display: flex;
            gap: 8px;
            align-items: center;
            padding: 9px;
            border-radius: 9px;
            background: #f7f5f6
        }

        .personagem.eliminado {
            opacity: .45;
            text-decoration: line-through
        }

        .personagem.acertou {
            outline: 2px solid #48a878
        }

        .quadra-divider {
            font-weight: 800
        }

        .feedback-box {
            padding: 12px;
            border-radius: 10px;
            margin-bottom: 12px
        }

        .feedback-box.success {
            background: #e7f7ed;
            color: #17683b
        }

        .feedback-box.error {
            background: #fff0f0;
            color: #a72c2c
        }

        .hidden {
            display: none !important
        }

        .game-over-overlay {
            position: fixed;
            inset: 0;
            background: rgba(20, 15, 20, .65);
            display: grid;
            place-items: center;
            padding: 18px;
            z-index: 1000
        }

        .game-over {
            background: #fff;
            border-radius: 18px;
            padding: 26px;
            max-width: 520px;
            width: 100%;
            text-align: center;
            max-height: 90vh;
            overflow: auto
        }

        .team-scoreboard {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            margin: 18px 0
        }

        .team-score {
            padding: 14px;
            border-radius: 12px;
            background: #eef5ff;
            display: grid
        }

        .team-score-red {
            background: #fff0f0
        }

        .winner-box {
            display: grid;
            gap: 5px
        }

        .btn {
            padding: 10px 16px;
            border-radius: 10px;
            cursor: pointer;
            border: 1px solid transparent
        }

        .btn-primary {
            background: #a94778;
            color: #fff
        }

        .btn-outline-primary {
            background: transparent;
            color: #a94778;
            border-color: #a94778
        }

        .alert {
            padding: 16px;
            border-radius: 12px;
            background: #fff4d8
        }

        .game-topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 18px;
            flex-wrap: wrap
        }

        .game-exit {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            padding: 11px 17px;
            border-radius: 999px;
            background: #fff;
            color: #a33e70;
            border: 1.5px solid #e8bfd2;
            text-decoration: none;
            font-weight: 800;
            box-shadow: 0 5px 16px rgba(120, 45, 85, .10);
            transition: transform .2s ease, box-shadow .2s ease, background .2s ease
        }

        .game-exit:hover {
            background: #fff0f6;
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(120, 45, 85, .16)
        }

        .game-exit:focus-visible {
            outline: 3px solid #c45a89;
            outline-offset: 3px
        }

        .game-exit-icon {
            font-size: 1.15rem;
            line-height: 1
        }

        @media(max-width:520px) {
            .game-topbar {
                align-items: stretch
            }

            .game-exit {
                width: 100%
            }
        }

        @media(max-width:760px) {
            .setup-players {
                grid-template-columns: repeat(2, minmax(0, 1fr))
            }

            .game-header {
                grid-template-columns: repeat(3, 1fr)
            }

            .quadra {
                grid-template-columns: 1fr
            }

            .quadra-divider {
                text-align: center
            }

            .answer-options {
                grid-template-columns: 1fr
            }
        }
    </style>
</head>

<body>
    <main class="game-shell">
        <header class="card-glass">
            <div class="game-topbar">
                <p>MathRun · Série <?= $serie ?>º ano</p>
                <a class="game-exit" href="../inicio.php"
                    aria-label="Sair da Queimada Matemática e voltar à tela principal">
                    <span class="game-exit-icon" aria-hidden="true">←</span>
                    <span>Sair do jogo</span>
                </a>
            </div>
            <h1>Queimada Matemática</h1>
            <p>Monte dois times, responda às questões e tente manter todos os jogadores em quadra.</p>
            <p><strong>Dificuldade:</strong>
                <a href="?dificuldade=facil">Fácil</a> ·
                <a href="?dificuldade=medio">Médio</a> ·
                <a href="?dificuldade=dificil">Difícil</a>
            </p>
        </header>

        <?php if (!$fase || !$questoes): ?>
            <section class="card-glass alert">
                Não encontrei questões cadastradas para o <?= $serie ?>º ano na dificuldade <?= h($dificuldade) ?>.
                Confira se importou o SQL de cadastro do jogo e das questões.
                <p><a href="../inicio.php">Voltar ao início</a></p>
            </section>
        <?php else: ?>
            <section class="team-setup card-glass" id="teamSetup">
                <h2>Monte sua equipe</h2>
                <p>Digite os nomes dos oito jogadores. Eles serão divididos entre os dois times.</p>
                <div class="setup-players">
                    <?php for ($i = 1; $i <= 8; $i++): ?>
                        <label class="setup-player-field">
                            <span>Jogador <?= $i ?></span>
                            <input type="text" class="nome-jogador-input" maxlength="30" placeholder="Jogador <?= $i ?>"
                                autocomplete="off">
                        </label>
                    <?php endfor; ?>
                </div>
                <div class="setup-preview" id="setupPreview" aria-live="polite"></div>
                <div class="setup-actions">
                    <button class="btn btn-outline-primary" id="sortearTimes" type="button">Sortear times</button>
                    <button class="btn btn-primary" id="iniciarPartida" type="button">Começar partida</button>
                </div>
            </section>

            <section class="game-header card-glass">
                <div class="hud-item"><span>Pontos</span><strong id="pontos">0</strong></div>
                <div class="hud-item"><span>XP</span><strong id="xp">0</strong></div>
                <div class="hud-item"><span>Vidas do time</span><strong id="vidas">4</strong></div>
                <div class="hud-item"><span>Questão</span><strong id="questaoAtual">1</strong></div>
                <div class="hud-item"><span>Cronômetro</span><strong><span id="tempo">60</span>s</strong></div>
                <div class="hud-item"><span>Progresso</span><strong id="progresso">0%</strong></div>
            </section>

            <section class="game-area card-glass" id="gameArea">
                <div class="question-box">
                    <div id="feedback" class="feedback-box hidden" role="status" aria-live="assertive"></div>
                    <h2 id="enunciado">Prepare os times para começar.</h2>
                </div>
                <div class="turn-indicator" id="turnIndicator">Prepare os times para começar.</div>
                <div class="active-player-card card-glass">
                    <span>Jogador da vez</span>
                    <strong id="jogadorDaVezNome">-</strong>
                    <small id="jogadorDaVezTime">-</small>
                </div>
                <div class="answer-area">
                    <div class="answer-options" id="answerOptions"></div>
                    <form id="answerForm" class="answer-form">
                        <label for="respostaInput">Digite a letra ou o texto da resposta</label>
                        <div class="answer-input-row">
                            <input id="respostaInput" type="text" maxlength="255" autocomplete="off"
                                placeholder="Ex.: A ou resposta">
                            <button class="btn btn-primary" type="submit">Responder</button>
                        </div>
                    </form>
                </div>
                <div class="quadra" aria-label="Times da queimada matemática">
                    <section class="time-panel time-azul">
                        <div class="time-heading"><span class="team-dot"></span>
                            <div><strong>Time Azul</strong><small>Jogadores disponíveis</small></div>
                        </div>
                        <div class="jogadores" id="timeAzul"></div>
                    </section>
                    <div class="quadra-divider">VS</div>
                    <section class="time-panel time-vermelho">
                        <div class="time-heading"><span class="team-dot"></span>
                            <div><strong>Time Vermelho</strong><small>Jogadores disponíveis</small></div>
                        </div>
                        <div class="jogadores" id="timeVermelho"></div>
                    </section>
                </div>
            </section>

            <div id="gameOver" class="game-over-overlay hidden" role="dialog" aria-modal="true"
                aria-labelledby="resultadoTitulo">
                <section class="game-over">
                    <h2 id="resultadoTitulo">Fim da partida</h2>
                    <div class="winner-box"><span>Vencedor</span><strong id="vencedor">-</strong></div>
                    <div class="team-scoreboard">
                        <div class="team-score"><span>Time Azul</span><strong
                                id="pontosAzulFinal">0</strong><small>pontos</small></div>
                        <div class="team-score team-score-red"><span>Time Vermelho</span><strong
                                id="pontosVermelhoFinal">0</strong><small>pontos</small></div>
                    </div>
                    <p>Pontuação: <strong id="finalPontos">0</strong></p>
                    <p>Acertos: <strong id="finalAcertos">0</strong></p>
                    <p>Erros: <strong id="finalErros">0</strong></p>
                    <p id="salvamentoStatus" class="alert hidden" role="status"></p>
                    <p><a class="btn btn-primary" href="?dificuldade=<?= h($dificuldade) ?>">Jogar novamente</a>
                        <a class="btn btn-outline-primary" href="../inicio.php">Voltar ao menu</a>
                    </p>
                </section>
            </div>
        <?php endif; ?>
    </main>

    <?php if ($fase && $questoes): ?>
        <script>
            const questoes = <?= json_encode($questoes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
            const faseId = <?= (int) $fase['id'] ?>;
            const dificuldade = <?= json_encode($dificuldade) ?>;

            let indice = 0, pontos = 0, xp = 0, acertos = 0, erros = 0;
            let tempo = 60, timer = null, combo = 0, turnLocked = false, partidaFinalizada = false;
            let timeDaVez = 'azul';
            let times = { azul: [], vermelho: [] };
            let jogadorDaVez = null, jogadorDaVezNome = '';
            let jogadoresEliminados = new Set();
            let pontosTimes = { azul: 0, vermelho: 0 };
            let timeEliminadoFinal = null;
            const respostasRegistradas = [];

            function embaralhar(lista) {
                const copia = [...lista];
                for (let i = copia.length - 1; i > 0; i--) {
                    const j = Math.floor(Math.random() * (i + 1));
                    [copia[i], copia[j]] = [copia[j], copia[i]];
                }
                return copia;
            }
            function escaparHtml(texto) {
                const div = document.createElement('div');
                div.textContent = String(texto ?? '');
                return div.innerHTML;
            }
            function obterNomesJogadores() {
                const nomes = [...document.querySelectorAll('.nome-jogador-input')]
                    .map(input => input.value.trim()).filter(Boolean);
                if (nomes.length !== 8) {
                    alert('Preencha os 8 nomes dos jogadores antes de continuar.');
                    return null;
                }
                return nomes;
            }
            function montarTimes() {
                const nomes = obterNomesJogadores();
                if (!nomes) return false;
                const jogadores = embaralhar(nomes);
                times = { azul: jogadores.slice(0, 4), vermelho: jogadores.slice(4, 8) };
                document.getElementById('setupPreview').innerHTML = `
        <div class="setup-team"><strong>Time Azul</strong><span>${times.azul.map(escaparHtml).join(' • ')}</span></div>
        <div class="setup-team"><strong>Time Vermelho</strong><span>${times.vermelho.map(escaparHtml).join(' • ')}</span></div>`;
                return true;
            }
            function renderizarTimes() {
                ['azul', 'vermelho'].forEach(time => {
                    const idElemento = time === 'azul' ? 'timeAzul' : 'timeVermelho';
                    document.getElementById(idElemento).innerHTML = times[time].map((nome, index) => {
                        const id = `${time}-${index}`;
                        const eliminado = jogadoresEliminados.has(id);
                        return `<div class="personagem ${eliminado ? 'eliminado' : ''}" data-jogador="${id}">
                <strong>${escaparHtml(nome)}</strong><span>${eliminado ? 'ELIMINADO' : 'Disponível'}</span></div>`;
                    }).join('');
                });
            }
            function prepararJogadorDaVez() {
                const ids = times[timeDaVez].map((_, i) => `${timeDaVez}-${i}`);
                const vivos = ids.filter(id => !jogadoresEliminados.has(id));
                if (!vivos.length) return false;
                jogadorDaVez = vivos[Math.floor(Math.random() * vivos.length)];
                jogadorDaVezNome = times[timeDaVez][Number(jogadorDaVez.split('-')[1])];
                document.getElementById('jogadorDaVezNome').textContent = jogadorDaVezNome;
                document.getElementById('jogadorDaVezTime').textContent = `Time ${timeDaVez === 'azul' ? 'Azul' : 'Vermelho'}`;
                document.getElementById('turnIndicator').textContent = `Time ${timeDaVez === 'azul' ? 'Azul' : 'Vermelho'} responde agora.`;
                return true;
            }
            function atualizarHud() {
                document.getElementById('pontos').textContent = pontos;
                document.getElementById('xp').textContent = xp;
                document.getElementById('vidas').textContent = times[timeDaVez].filter((_, i) => !jogadoresEliminados.has(`${timeDaVez}-${i}`)).length;
                document.getElementById('questaoAtual').textContent = Math.min(indice + 1, questoes.length);
                document.getElementById('tempo').textContent = tempo;
                document.getElementById('progresso').textContent = Math.round((indice / questoes.length) * 100) + '%';
            }
            function mostrarQuestao() {
                if (indice >= questoes.length) return finalizarJogo();
                const q = questoes[indice];
                document.getElementById('enunciado').textContent = q.enunciado;
                const alternativas = { A: q.alternativa_a, B: q.alternativa_b, C: q.alternativa_c, D: q.alternativa_d };
                document.getElementById('answerOptions').innerHTML = Object.entries(alternativas)
                    .filter(([, texto]) => texto !== '')
                    .map(([letra, texto]) => `<div class="answer-option"><strong>${letra}</strong><span>${escaparHtml(texto)}</span></div>`).join('');
                if (!prepararJogadorDaVez()) return finalizarJogo();
                renderizarTimes();
                document.getElementById('respostaInput').value = '';
                document.getElementById('feedback').className = 'feedback-box hidden';
                document.getElementById('feedback').textContent = '';
                tempo = 60;
                atualizarHud();
                clearInterval(timer);
                timer = setInterval(() => {
                    tempo--;
                    if (tempo <= 0) {
                        tempo = 0;
                        clearInterval(timer);
                        registrarResposta('', false);
                    }
                    atualizarHud();
                }, 1000);
            }
            function normalizarResposta(valor) {
                return String(valor).trim().toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
            }
            function registrarResposta(respostaDigitada, correta) {
                const q = questoes[indice];
                if (!q || turnLocked) return;
                turnLocked = true;
                clearInterval(timer);
                const timeResposta = timeDaVez;
                const tempoResposta = 60 - tempo;
                const alternativas = { A: q.alternativa_a, B: q.alternativa_b, C: q.alternativa_c, D: q.alternativa_d };
                const respostaCorreta = q.resposta_correta;
                const respostaTexto = respostaDigitada || 'Tempo esgotado';
                if (correta) {
                    combo++;
                    acertos++;
                    const base = dificuldade === 'dificil' ? 180 : dificuldade === 'medio' ? 140 : 100;
                    const bonus = combo * 50;
                    pontos += base + bonus;
                    pontosTimes[timeResposta] += base + bonus;
                    xp += dificuldade === 'dificil' ? 30 : dificuldade === 'medio' ? 20 : 15;
                    const feedback = document.getElementById('feedback');
                    feedback.textContent = 'Resposta correta! Excelente!';
                    feedback.className = 'feedback-box success';
                    document.querySelector(`.personagem[data-jogador="${CSS.escape(jogadorDaVez)}"]`)?.classList.add('acertou');
                } else {
                    combo = 0;
                    erros++;
                    jogadoresEliminados.add(jogadorDaVez);
                    const feedback = document.getElementById('feedback');
                    feedback.textContent = respostaDigitada
                        ? `Resposta incorreta. Correta: ${respostaCorreta}. ${alternativas[respostaCorreta]}`
                        : `Tempo esgotado. Correta: ${respostaCorreta}. ${alternativas[respostaCorreta]}`;
                    feedback.className = 'feedback-box error';
                }

                respostasRegistradas.push({
                    questao_id: q.id,
                    resposta: respostaTexto,
                    correta: correta ? 1 : 0,
                    tempo_resposta: tempoResposta
                });

                indice++;
                const restantes = times[timeResposta].filter((_, i) => !jogadoresEliminados.has(`${timeResposta}-${i}`)).length;
                if (restantes === 0) timeEliminadoFinal = timeResposta;
                timeDaVez = timeDaVez === 'azul' ? 'vermelho' : 'azul';
                atualizarHud();

                setTimeout(() => {
                    if (indice >= questoes.length || timeEliminadoFinal) finalizarJogo();
                    else {
                        turnLocked = false;
                        mostrarQuestao();
                    }
                }, 900);
            }
            function responderComJogador(event) {
                event.preventDefault();
                if (turnLocked) return;
                const q = questoes[indice];
                if (!q) return;
                const digitada = normalizarResposta(document.getElementById('respostaInput').value);
                if (!digitada) return;
                const alternativas = { A: q.alternativa_a, B: q.alternativa_b, C: q.alternativa_c, D: q.alternativa_d };
                const letra = Object.keys(alternativas).find(k =>
                    digitada === k.toLowerCase() || digitada === normalizarResposta(alternativas[k])
                );
                if (!letra) {
                    document.getElementById('respostaInput').focus();
                    return;
                }
                registrarResposta(alternativas[letra], letra === q.resposta_correta);
            }
            async function finalizarJogo() {
                if (partidaFinalizada) return;
                partidaFinalizada = true;
                clearInterval(timer);
                const vencedor = timeEliminadoFinal
                    ? (timeEliminadoFinal === 'azul' ? 'Time Vermelho' : 'Time Azul')
                    : pontosTimes.azul === pontosTimes.vermelho
                        ? 'Empate'
                        : (pontosTimes.azul > pontosTimes.vermelho ? 'Time Azul' : 'Time Vermelho');

                document.getElementById('vencedor').textContent = vencedor;
                document.getElementById('resultadoTitulo').textContent = vencedor === 'Empate' ? 'Partida empatada' : `${vencedor} venceu!`;
                document.getElementById('pontosAzulFinal').textContent = pontosTimes.azul;
                document.getElementById('pontosVermelhoFinal').textContent = pontosTimes.vermelho;
                document.getElementById('finalPontos').textContent = pontos;
                document.getElementById('finalAcertos').textContent = acertos;
                document.getElementById('finalErros').textContent = erros;
                document.getElementById('gameOver').classList.remove('hidden');

                try {
                    const saveResponse = await fetch(window.location.href, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            acao: 'salvar_partida', fase_id: faseId, pontuacao: pontos,
                            acertos, erros, xp_ganho: xp, respostas: respostasRegistradas,
                            pontos_times: pontosTimes,
                            time_eliminado_final: timeEliminadoFinal
                        })
                    });
                    const resultado = await saveResponse.json();
                    if (!saveResponse.ok || !resultado.success) throw new Error(resultado.message || 'Não foi possível salvar a partida.');
                    if (resultado.medalha_desbloqueada) {
                        const status = document.getElementById('salvamentoStatus');
                        status.textContent = '🏆 Conquista desbloqueada: Queimada Campeã!';
                        status.classList.remove('hidden');
                    }
                } catch (erro) {
                    const status = document.getElementById('salvamentoStatus');
                    status.textContent = erro.message;
                    status.classList.remove('hidden');
                }
            }
            document.getElementById('sortearTimes').addEventListener('click', montarTimes);
            document.getElementById('iniciarPartida').addEventListener('click', () => {
                if (!montarTimes()) return;
                document.getElementById('teamSetup').classList.add('hidden');
                document.getElementById('gameArea').classList.add('ativo');
                renderizarTimes();
                mostrarQuestao();
            });
            document.getElementById('answerForm').addEventListener('submit', responderComJogador);
        </script>
    <?php endif; ?>
</body>

</html>