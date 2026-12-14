<?php

namespace App\Modules\Core\Files;

use RuntimeException;

/** Asks ClamAV about a file over its own protocol (INSTREAM). Anything but a clear answer is a failure. */
class Scanner
{
    /**
     * @return bool false when something was found
     *
     * @throws RuntimeException when the file could not be scanned
     */
    public function isClean(string $path): bool
    {
        $host = config('files.scanner.host');
        $socket = is_string($host) && $host !== ''
            ? @stream_socket_client('tcp://'.$host.':'.config('files.scanner.port'), $code, $error, 5)
            : false;
        $file = fopen($path, 'rb');

        if ($socket === false || $file === false) {
            throw new RuntimeException('The virus scanner cannot be reached.');
        }

        try {
            stream_set_timeout($socket, 60);
            $this->send($socket, "zINSTREAM\0");

            while (($chunk = (string) fread($file, 65536)) !== '') {
                $this->send($socket, pack('N', strlen($chunk)).$chunk);
            }
            $this->send($socket, pack('N', 0));
            $reply = rtrim((string) stream_get_contents($socket), "\0\n");
        } finally {
            fclose($file);
            fclose($socket);
        }

        return match (true) {
            $reply === 'stream: OK' => true,
            str_ends_with($reply, ' FOUND') => false,
            default => throw new RuntimeException("The virus scanner did not answer: {$reply}"),
        };
    }

    /** @param  resource  $socket  a socket may take less than it is given */
    private function send($socket, string $data): void
    {
        while ($data !== '') {
            $sent = @fwrite($socket, $data);

            if ($sent === false || $sent === 0) {
                throw new RuntimeException('The virus scanner stopped listening.');
            }
            $data = substr($data, $sent);
        }
    }
}
