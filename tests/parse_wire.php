<?php

declare(strict_types=1);

/** Decode the wire independently of PHPMailer for tests and benchmark setup. */
function parseWire(string $wire): array
{
    $process = proc_open(
        ['python3', __DIR__ . '/parse_mime.py'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        __DIR__,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start MIME decoder.');
    }
    $written = fwrite($pipes[0], $wire);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $written !== strlen($wire) || $out === false || $error !== '') {
        throw new RuntimeException('Independent MIME parser failed.');
    }
    return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
}
