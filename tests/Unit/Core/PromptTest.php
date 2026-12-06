<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use Naf\CLI\Core\AbstractCommand;
use Naf\CLI\Core\Console;
use Naf\CLI\Core\Input;
use Naf\CLI\Core\Output;
use Naf\CLI\Support\CommandRegistry;
use PHPUnit\Framework\TestCase;

final class StrictCommand extends AbstractCommand
{
    public const NAME = 'test:strict';

    protected function configure(): void
    {
        $this->strictOptions()->addOption('team', 't', true);
    }

    public function run(Input $input, Output $output): int
    {
        return self::SUCCESS;
    }
}

final class PromptTest extends TestCase
{
    public function testStrictCommandsRejectTyposBeforeRunning(): void
    {
        $registry = new CommandRegistry();
        $registry->add(StrictCommand::class);
        $console = new Console($registry);
        ob_start();

        try {
            self::assertSame(0, $console->run(['naf', 'test:strict', '-t', '1']));
            self::assertSame(1, $console->run(['naf', 'test:strict', '--teem=1']));
            self::assertSame(1, $console->run(['naf', 'test:strict', '-x']));
            self::assertStringContainsString('Unknown option', ob_get_contents());
        } finally {
            ob_end_clean();
        }
        self::assertNull((new Input(['--unknown'], []))->getOption('unknown'));
    }

    public function testPipedAnswersDefaultsAndCancellation(): void
    {
        $code = <<<'CODE'
        require 'vendor/autoload.php';
        $input = new Naf\CLI\Core\Input([], []);
        if ($input->isInteractive() || !$input->confirm('Continue') ||
            $input->choice('Key', ['a'=>'A'], 'a') !== 'a' ||
            $input->secret('Password') !== '  private  ') exit(2);
        foreach (['invalid', 'eof'] as $case) {
            try {
                $input->confirm('Continue');
                exit(3);
            } catch (Naf\CLI\Exception\ConsoleException $error) {
                echo $error->getMessage(), PHP_EOL;
            }
        }
        CODE;
        $process = proc_open([PHP_BINARY, '-r', $code], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, dirname(__DIR__, 3));
        fwrite($pipes[0], "Y\n\n  private  \r\nmaybe\n");
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), $output);
        self::assertSame("Enter yes or no.\nInput cancelled.\n", $output);
    }
}
