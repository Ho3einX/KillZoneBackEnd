<?php

declare(strict_types=1);

namespace Tests\Concurrency;

/** Spawns parallel worker processes released simultaneously by a barrier file. */
trait ConcurrencyHelper
{
    /** @param array<int, array{0:string,1:array}> $jobs @return array<int, array> */
    protected function parallel(array $jobs): array
    {
        $barrier = sys_get_temp_dir() . '/kz-barrier-' . bin2hex(random_bytes(6));
        $procs = [];
        foreach ($jobs as $i => [$action, $args]) {
            $cmd = [PHP_BINARY, __DIR__ . '/worker.php', $action, json_encode($args), $barrier];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $procs[$i] = [$p, $pipes];
        }
        usleep(400000); // let all workers boot and connect
        touch($barrier);
        $results = [];
        foreach ($procs as $i => [$p, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($p);
            $results[$i] = json_decode((string) $out, true) ?? ['ok' => false, 'code' => 'crash', 'raw' => $out . $err];
        }
        @unlink($barrier);
        return $results;
    }
}
