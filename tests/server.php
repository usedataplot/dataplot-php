<?php

// A stand-in for the ingestion service, for `php -S`. It keeps every batch in a file, and answers
// with what is in another.
$folder = (string) getenv('FAKE_SERVER');
$answers = json_decode((string) file_get_contents("{$folder}/answers"), true);
$answer = array_shift($answers) ?? 202;
file_put_contents("{$folder}/answers", json_encode($answers));
file_put_contents("{$folder}/requests", json_encode([
    'path' => $_SERVER['REQUEST_URI'],
    'key' => $_SERVER['HTTP_AUTHORIZATION'],
    'events' => json_decode((string) file_get_contents('php://input'), true)['events'],
]) . "\n", FILE_APPEND);
http_response_code($answer);
if ($answer === 429) {
    header('Retry-After: 0');
}
echo '{"accepted":1,"rejected":[]}';
