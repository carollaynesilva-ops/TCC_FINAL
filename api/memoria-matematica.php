<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/config.php';

function responderJson(array $dados, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($dados, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responderJson(['sucesso' => false, 'mensagem' => 'Método não permitido.'], 405);
}

$usuarioId = (int) ($_SESSION['usuario_id'] ?? 0);
if ($usuarioId <= 0) {
    responderJson(['sucesso' => false, 'mensagem' => 'Faça login novamente para salvar a partida.'], 401);
}

$dados = json_decode(file_get_contents('php://input'), true);
if (!is_array($dados)) {
    responderJson(['sucesso' => false, 'mensagem' => 'Dados da partida inválidos.'], 400);
}

try {
    $usuarioStmt = $pdo->prepare('SELECT id, serie FROM usuarios WHERE id = ? LIMIT 1');
    $usuarioStmt->execute([$usuarioId]);
    $usuario = $usuarioStmt->fetch(PDO::FETCH_ASSOC);
    if (!$usuario) {
        responderJson(['sucesso' => false, 'mensagem' => 'Usuário não encontrado.'], 404);
    }

    $jogoStmt = $pdo->prepare("SELECT id FROM jogos WHERE nome = 'Memória Matemática' AND ativo = 1 LIMIT 1");
    $jogoStmt->execute();
    $jogoId = (int) $jogoStmt->fetchColumn();
    if ($jogoId <= 0) {
        throw new RuntimeException('Jogo Memória Matemática não encontrado ou inativo.');
    }

    $faseId = (int) ($dados['fase_id'] ?? 0);
    $faseStmt = $pdo->prepare('SELECT id FROM fases WHERE id = ? AND jogo_id = ? AND serie = ? LIMIT 1');
    $faseStmt->execute([$faseId, $jogoId, (int) $usuario['serie']]);
    if (!$faseStmt->fetchColumn()) {
        throw new RuntimeException('Não foi possível validar a fase desta partida.');
    }

    $acertos = max(0, (int) ($dados['acertos'] ?? 0));
    $erros = max(0, (int) ($dados['erros'] ?? 0));
    $pontuacao = max(0, (int) ($dados['pontuacao'] ?? 0));

    $totalStmt = $pdo->prepare('SELECT COUNT(*) FROM questoes q INNER JOIN fases f ON f.id = q.fase_id WHERE f.jogo_id = ? AND f.serie = ?');
    $totalStmt->execute([$jogoId, (int) $usuario['serie']]);
    $totalQuestoes = (int) $totalStmt->fetchColumn();
    $paresTotal = max(0, (int) ($dados['pares_total'] ?? 0));

    if ($totalQuestoes <= 0 || $paresTotal !== $totalQuestoes || $acertos !== $totalQuestoes) {
        throw new RuntimeException('A partida ainda não foi concluída.');
    }

    // XP: 10 pontos de experiência por par encontrado.
    $xpGanho = $acertos * 10;

    $pdo->beginTransaction();

    $historico = $pdo->prepare('INSERT INTO historico_partidas (usuario_id, jogo_id, fase_id, pontuacao, acertos, erros, dicas_usadas) VALUES (?, ?, ?, ?, ?, ?, 0)');
    $historico->execute([$usuarioId, $jogoId, $faseId, $pontuacao, $acertos, $erros]);

    $atualizarUsuario = $pdo->prepare('UPDATE usuarios SET xp = COALESCE(xp, 0) + ?, pontuacao_total = COALESCE(pontuacao_total, 0) + ? WHERE id = ?');
    $atualizarUsuario->execute([$xpGanho, $pontuacao, $usuarioId]);

    $medalhaStmt = $pdo->prepare("SELECT id FROM medalhas WHERE nome = 'Memória de Elefante' LIMIT 1");
    $medalhaStmt->execute();
    $medalhaId = (int) $medalhaStmt->fetchColumn();
    $medalhaDesbloqueada = false;

    if ($medalhaId > 0) {
        $desbloquear = $pdo->prepare('INSERT IGNORE INTO usuario_medalhas (usuario_id, medalha_id) VALUES (?, ?)');
        $desbloquear->execute([$usuarioId, $medalhaId]);
        $medalhaDesbloqueada = $desbloquear->rowCount() > 0;
    }

    $pdo->commit();

    responderJson([
        'sucesso' => true,
        'xp_ganho' => $xpGanho,
        'medalha_desbloqueada' => $medalhaDesbloqueada,
        'mensagem' => 'Partida salva com sucesso.'
    ]);
} catch (Throwable $erro) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    responderJson(['sucesso' => false, 'mensagem' => $erro->getMessage()], 400);
}
