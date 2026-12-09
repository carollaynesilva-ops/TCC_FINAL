
<?php

session_start();

require_once __DIR__ . '/../config/config.php';

/* =========================
   VERIFICAR LOGIN
========================= */

if (!isset($_SESSION["usuario_id"])) {
    header("Location: ../login.php");
    exit;
}

$usuarioId = (int) $_SESSION["usuario_id"];

if ($usuarioId <= 0) {
    header("Location: ../login.php");
    exit;
}

/* =========================
   BUSCAR ALUNO
========================= */

$stmt = $pdo->prepare("
    SELECT id, nome, serie
    FROM usuarios
    WHERE id = ?
    LIMIT 1
");

$stmt->execute([$usuarioId]);

$aluno = $stmt->fetch();

if (!$aluno) {
    session_destroy();
    header("Location: ../login.php");
    exit;
}

$serie = (int) $aluno["serie"];

if ($serie < 6 || $serie > 9) {
    die("Não foi possível identificar a série do aluno.");
}

/* =========================
   BUSCAR JOGO
========================= */

$stmt = $pdo->prepare("
    SELECT id, nome, descricao
    FROM jogos
    WHERE nome = 'Memória Matemática'
      AND ativo = TRUE
    LIMIT 1
");

$stmt->execute();

$jogo = $stmt->fetch();

if (!$jogo) {
    die("Jogo não encontrado ou está inativo.");
}

$jogoId = (int) $jogo["id"];

/* =========================
   BUSCAR QUESTÕES
========================= */

$stmt = $pdo->prepare("
    SELECT
        q.id,
        q.fase_id,
        q.pergunta AS enunciado,
        q.resposta_correta,
        f.nivel_dificuldade AS dificuldade,
        q.pontuacao

    FROM questoes q

    INNER JOIN fases f
        ON f.id = q.fase_id

    WHERE f.jogo_id = ?
      AND f.serie = ?

    ORDER BY f.numero ASC, q.id ASC
");

$stmt->execute([
    $jogoId,
    $serie
]);

$perguntasBanco = $stmt->fetchAll();

if (empty($perguntasBanco)) {
    die("Nenhuma pergunta foi cadastrada para este jogo na sua série.");
}

/* =========================
   DADOS PARA O JAVASCRIPT
========================= */

$perguntasPublicas = [];

foreach ($perguntasBanco as $pergunta) {

    $perguntasPublicas[] = [
        "id" => (int) $pergunta["id"],
        "fase_id" => (int) $pergunta["fase_id"],
        "enunciado" => $pergunta["enunciado"],
        "resposta_correta" => $pergunta["resposta_correta"],
        "dificuldade" => $pergunta["dificuldade"],
        "pontuacao" => (int) $pergunta["pontuacao"]
    ];
}

?>

<!DOCTYPE html>
<html lang="pt-BR">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Memória Matemática | MathRun</title>

    <link
        rel="stylesheet"
        href="../assets/css/memoria-matematica.css"
    >

    <?php require_once __DIR__ . '/../includes/acessibilidade-head.php'; ?>

</head>

<body>

<main class="pagina-jogo">

    <!-- CABEÇALHO -->

    <header class="game-header">

        <a
            href="../inicio.php"
            class="back-button"
        >
            ← Voltar aos jogos
        </a>

        <div class="game-brand">

            <div class="game-brand-icon">
                🧠
            </div>

            <div>
                <span>MathRun</span>
                <strong>Memória Matemática</strong>
            </div>

        </div>

        <div class="player-info">

            <span>Aluno</span>

            <strong>
                <?= htmlspecialchars(
                    $aluno["nome"],
                    ENT_QUOTES,
                    "UTF-8"
                ) ?>
            </strong>

        </div>

    </header>

    <!-- STATUS -->

    <section class="status-jogo">

        <div class="status-card">
            <span>🎯</span>

            <div>
                <small>Pares</small>
                <strong id="paresEncontrados">0</strong>
            </div>
        </div>

        <div class="status-card">
            <span>⭐</span>

            <div>
                <small>Pontuação</small>
                <strong id="pontuacao">0</strong>
            </div>
        </div>

        <div class="status-card">
            <span>✅</span>

            <div>
                <small>Acertos</small>
                <strong id="acertos">0</strong>
            </div>
        </div>

        <div class="status-card">
            <span>❌</span>

            <div>
                <small>Erros</small>
                <strong id="erros">0</strong>
            </div>
        </div>

    </section>

    <!-- PROGRESSO -->

    <section class="progresso-container">

        <div class="progresso-info">
            <span>Progresso</span>
            <strong id="progressoTexto">0%</strong>
        </div>

        <div class="barra-progresso">

            <div
                id="barraProgresso"
                class="barra-preenchida"
                style="width: 0%;"
            ></div>

        </div>

    </section>

    <!-- INSTRUÇÕES -->

    <section class="instrucoes">

        <div class="instrucoes-icone">
            💡
        </div>

        <div>

            <strong>Como jogar?</strong>

            <p>
                Clique em duas cartas para revelar seu conteúdo.
                Encontre o resultado correspondente à operação.
            </p>

        </div>

    </section>

    <!-- ÁREA DO JOGO -->

    <section class="area-jogo">

        <div class="cabecalho-area">

            <div>
                <span class="etiqueta">DESAFIO</span>
                <h2>Encontre os pares matemáticos</h2>
            </div>

            <div
                id="dificuldadeAtual"
                class="dificuldade"
            >
                Fácil
            </div>

        </div>

        <!-- TABULEIRO -->

        <div
            id="tabuleiro"
            class="tabuleiro"
        ></div>

        <!-- FEEDBACK -->

        <div
            id="feedback"
            class="feedback hidden"
        ></div>

        <!-- AÇÕES -->

        <div class="acoes">

            <button
                type="button"
                id="reiniciarJogo"
                class="botao-secundario"
            >
                🔄 Reiniciar
            </button>

        </div>

    </section>

    <!-- DICA -->

    <section class="dica-card">

        <span>🧠</span>

        <div>
            <strong>Dica</strong>

            <p>
                Tente memorizar a posição das cartas que você já revelou.
                Isso ajuda a encontrar os pares mais rapidamente.
            </p>
        </div>

    </section>

</main>

<!-- DADOS PARA O JAVASCRIPT -->

<script>
window.MathPlayMemoria = {

    perguntas: <?= json_encode(
        $perguntasPublicas,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_HEX_TAG |
        JSON_HEX_AMP |
        JSON_HEX_APOS |
        JSON_HEX_QUOT
    ) ?>,

    usuarioId: <?= (int) $usuarioId ?>,

    jogoId: <?= (int) $jogoId ?>,

    serie: <?= (int) $serie ?>

};
</script>

<!-- JAVASCRIPT DO JOGO -->

<script src="../assets/js/memoria-matematica.js"></script>

<?php require_once __DIR__ . '/../includes/acessibilidade.php'; ?>

</body>
</html>
