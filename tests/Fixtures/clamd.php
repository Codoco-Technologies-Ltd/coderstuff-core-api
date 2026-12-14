<?php

// A stand-in for clamd in tests: speaks INSTREAM and finds "a virus" where the file holds the marker.
// A marker rather than the EICAR file, which antivirus software on a developer's machine would take away.
$server = stream_socket_server('tcp://127.0.0.1:'.($_SERVER['argv'][1] ?? ''));

if ($server === false) {
    exit(1);
}

for (; ;) {
    $client = @stream_socket_accept($server, -1);

    if ($client === false) {
        continue;
    }

    $command = stream_get_line($client, 32, "\0");
    $data = '';

    while (strlen($head = (string) stream_get_contents($client, 4)) === 4 && ($length = (unpack('N', $head) ?: [1 => 0])[1]) > 0) {
        $data .= stream_get_contents($client, $length);
    }

    if ($command !== false && $command !== '') {
        $reply = $command === 'zINSTREAM'
            ? 'stream: '.(str_contains($data, 'VIRUS-FOR-TEST') ? 'Test-Signature FOUND' : 'OK')
            : 'UNKNOWN COMMAND';
        fwrite($client, "{$reply}\0");
    }

    fclose($client);
}
