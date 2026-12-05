<?php

// A model server for `php -S`, answering chat completions as a stream: the
// first turn calls the tool named in the user's message (ask, or read_file),
// the next answers with what the tool gave back.
declare(strict_types=1);

$request = json_decode((string) file_get_contents('php://input'), true) ?: [];
$messages = $request['messages'] ?? [];
$last = end($messages) ?: [];
header('Content-Type: text/event-stream');
$send = static function (array $delta, ?string $finish = null): void {
    echo 'data: ' . json_encode(['choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]]]) . "\n\n";
};
if (($last['role'] ?? '') === 'tool') {
    $send(['role' => 'assistant', 'content' => 'Tool said: ' . (is_string($last['content'] ?? null) ? $last['content'] : json_encode($last['content']))]);
    $send([], 'stop');
} else {
    $user = '';
    foreach ($messages as $message) {
        if (($message['role'] ?? '') === 'user') {
            $user = is_string($message['content']) ? $message['content'] : json_encode($message['content']);
        }
    }
    $call = str_contains($user, 'read')
        ? ['name' => 'read_file', 'arguments' => json_encode(['path' => 'note.txt'])]
        : ['name' => 'ask', 'arguments' => json_encode(['question' => 'Tea or coffee?', 'options' => [['label' => 'Tea'], ['label' => 'Coffee']]])];
    $send(['role' => 'assistant', 'tool_calls' => [['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => $call]]]);
    $send([], 'tool_calls');
}
echo "data: [DONE]\n\n";
