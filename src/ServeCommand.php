<?php

declare(strict_types=1);

namespace Leaf\Console;

use Leaf\Sprout\Command;

class ServeCommand extends Command
{
    protected $signature = 'serve
        {filename? : The PHP script to run}
        {--p|port=5500 : Port to run app on}
        {--nc|no-concurrent? : Run PHP server without Vite server}
        {--classic? : Use the built-in PHP server instead of Eien}
        {--no-eien? : Same as --classic}
        {--prod? : Serve with Eien the way production does}';

    protected $description = 'Run a server to serve your Leaf app';

    /**
     * Is Eien the one serving the app?
     * @var bool
     */
    protected $eien = false;

    protected function handle(): int
    {
        if (!sprout()->composer()->json()) {
            $this->writeln('<error>No composer.json found in the current directory.</error>');

            return 1;
        }

        if (!sprout()->composer()->hasDependencies()) {
            $this->writeln('<info>Installing dependencies...</info>');

            if (!sprout()->composer()->install()->isSuccessful()) {
                $this->writeln('<error>❌  Failed to install dependencies.</error>');

                return 1;
            }
        }

        if ($this->isMVCApp()) {
            // delegate to the app's own console by explicit path — a bare
            // `leaf` can resolve to another package's vendor/bin shim
            $appConsole = escapeshellarg(getcwd() . '/leaf');

            // --no-eien is the spelling every mvc-core that knows Eien understands
            $flags = ($this->classic() ? ' --no-eien' : '') . ($this->option('prod') ? ' --prod' : '');

            return (int) sprout()->run("php $appConsole serve --port={$this->option('port')}$flags --ansi", null);
        }

        $port = $this->option('port');

        if (file_exists(getcwd() . '/docker-compose.yml')) {
            return sprout()->process('docker compose up')->setTimeout(null)->run();
        }

        while ($this->portTaken((int) $port)) {
            $this->writeln("  \033[90mPort $port is in use, trying " . ($port + 1) . "\033[0m");
            $port++;
        }

        $useConcurrent = !$this->option('no-concurrent') && (file_exists(getcwd() . '/vite.config.js') && file_exists(getcwd() . '/package.json'));
        $command = $this->serverCommand($port);

        $this->banner($port);

        $server = sprout()->process($command)->setTimeout(null);

        if (!$useConcurrent) {
            return $server->run($this->serverOutput());
        }

        // run vite alongside the PHP server ourselves — no npx/concurrently,
        // whose nested quoting breaks on Windows shells
        $vite = sprout()->process('npm run dev')->setTimeout(null);
        $vite->start(function ($type, $buffer) {
            echo "\033[0;35m[vite]\033[0m $buffer";
        });

        $exitCode = $server->run($this->serverOutput());

        $vite->stop();

        return $exitCode;
    }

    /**
     * The lines printed above the server's own output
     */
    protected function banner($port): void
    {
        $version = $this->leafVersion();
        $arrow = "  \033[32m➜\033[0m  ";

        if ($this->eien) {
            $engine = "Eien \033[90m(" . ($this->option('prod') ? 'production mode' : 'worker mode, restarts when files change') . ")\033[0m";
        } else {
            $engine = "PHP's built-in server";
        }

        $this->writeln("\n  \033[1;32mLeaf\033[0m" . ($version ? " \033[90m$version\033[0m" : '') . "\n");
        $this->writeln("$arrow\033[1mLocal:\033[0m   \033[36mhttp://localhost:$port\033[0m");
        $this->writeln("$arrow\033[1mEngine:\033[0m  $engine");

        if ($this->eien) {
            $this->writeln("  \033[90m➜  Classic: leaf serve --classic\033[0m");
        }

        $this->writeln("\n  \033[90mPress Ctrl+C to stop\033[0m\n");
    }

    protected function leafVersion(): ?string
    {
        $installed = @json_decode((string) @file_get_contents(getcwd() . '/vendor/composer/installed.json'), true);

        foreach ($installed['packages'] ?? [] as $package) {
            if (($package['name'] ?? '') === 'leafs/leaf') {
                return $package['version'] ?? null;
            }
        }

        return null;
    }

    /**
     * Both servers end up printing one line per request: the time, status,
     * method and path. PHP's built-in server prints three lines of its own
     * for each, and Eien sends a JSON line. Everything else is let through.
     */
    protected function serverOutput(): callable
    {
        $carry = '';
        $held = null;

        // a request line from the built-in server waits here for its time,
        // which arrives on the next line, and is printed without one if none comes
        $flush = function (?float $took = null) use (&$held) {
            if ($held !== null) {
                echo $held . ($took === null ? '' : "  \033[90m" . number_format($took * 1000, 1) . "ms\033[0m") . "\n";
                $held = null;
            }
        };

        return function ($type, $buffer) use (&$carry, &$held, $flush) {
            $lines = explode("\n", $carry . $buffer);
            $carry = array_pop($lines);

            foreach ($lines as $line) {
                $line = rtrim($line, "\r");

                if (strpos($line, 'leaf-serve-took ') === 0) {
                    $flush((float) substr($line, 16));

                    continue;
                }

                $flush();

                // Eien reports each request as one JSON line
                if (($line[0] ?? '') === '{' && ($entry = json_decode($line, true)) && isset($entry['request'], $entry['status'])) {
                    $color = $entry['status'] >= 500 ? 31 : ($entry['status'] >= 400 ? 33 : 32);
                    $took = isset($entry['duration']) ? "  \033[90m" . number_format($entry['duration'] * 1000, 1) . "ms\033[0m" : '';

                    echo "  \033[90m" . date('H:i:s', (int) ($entry['ts'] ?? time())) . "\033[0m  \033[{$color}m{$entry['status']}\033[0m  " . str_pad($entry['request']['method'] ?? '', 6) . " {$entry['request']['uri']}$took\n";

                    continue;
                }

                if (preg_match('/^\[\w+ \w+ +\d+ (\d\d:\d\d:\d\d) \d+\] (.*)$/', $line, $stamped)) {
                    [, $time, $rest] = $stamped;

                    if (preg_match('/ (Accepted|Closing)$/', $rest) || strpos($rest, 'Closed without sending a request') !== false || strpos($rest, 'Development Server') !== false) {
                        continue;
                    }

                    if (preg_match('/\[(\d{3})\]: (\w+) (.*)$/', $rest, $request)) {
                        $color = $request[1] >= 500 ? 31 : ($request[1] >= 400 ? 33 : 32);

                        $held = "  \033[90m$time\033[0m  \033[{$color}m{$request[1]}\033[0m  " . str_pad($request[2], 6) . " {$request[3]}";

                        continue;
                    }

                    $line = "  \033[90m$time\033[0m  $rest";
                }

                echo "$line\n";
            }
        };
    }

    /**
     * Eien serves the app once it is installed (leaf create --eien or
     * leaf install eien), unless --classic asks for PHP's built-in server
     */
    protected function serverCommand($port): string
    {
        // exec, so stopping the CLI stops the server and leaves nothing on the port
        // the timer is skipped when the machine already prepends a file of its own
        $timer = ini_get('auto_prepend_file') ? '' : ' -d auto_prepend_file=' . escapeshellarg(__DIR__ . '/Utils/serve-timer.php');
        $classic = (DIRECTORY_SEPARATOR === '\\' ? '' : 'exec ') . "php$timer -S localhost:$port";
        $eien = getcwd() . '/vendor/leafs/eien/src';

        if ($this->classic() || DIRECTORY_SEPARATOR === '\\' || !file_exists("$eien/Runner.php")) {
            return $classic;
        }

        // Eien's two classes stand alone, so the app's autoloader is not needed
        require_once "$eien/Runtime.php";
        require_once "$eien/Runner.php";

        if (!\Leaf\Eien\Runtime::supported()) {
            return $classic;
        }

        try {
            $command = \Leaf\Eien\Runner::command([
                'root' => getcwd(),
                'port' => $port,
                'prod' => (bool) $this->option('prod'),
                'requests' => true,
            ], function (string $line) {
                $this->writeln("  \033[90m$line\033[0m");
            });
        } catch (\Throwable $e) {
            if ($this->option('prod')) {
                throw $e;
            }

            $this->writeln("  \033[90mEien could not start ({$e->getMessage()}), using PHP's built-in server\033[0m");

            return $classic;
        }

        $this->eien = true;

        return "exec $command";
    }

    protected function portTaken(int $port): bool
    {
        $connection = @fsockopen('localhost', $port, $errno, $error, 0.2);

        if (!$connection) {
            return false;
        }

        fclose($connection);

        return true;
    }

    protected function classic(): bool
    {
        return (bool) ($this->option('classic') || $this->option('no-eien'));
    }

    protected function isMVCApp()
    {
        $directory = getcwd();

        return is_dir("$directory/app/views") && file_exists("$directory/leaf") && is_dir("$directory/public");
    }
}
