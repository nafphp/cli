<?php

declare(strict_types=1);

namespace Naf\CLI\Core;

use Naf\CLI\Exception\ConsoleException;

class Input
{
    private array $definition;
    private array $arguments = [];
    private array $options   = [];

    /**
     * @throws ConsoleException
     */
    public function __construct(array $parameters, array $definition)
    {
        $this->definition = $definition;
        $this->parse($parameters);
    }

    /**
     * @throws ConsoleException
     */
    private function parse(array $parameters): void
    {
        $options   = [];
        $arguments = [];

        $i = 0;
        while ($i < count($parameters)) {
            $parameter = $parameters[$i];

            if (!str_starts_with($parameter, '-')) {
                $arguments[] = $parameter;
                $i++;
                continue;
            }

            // Only long options accept an inline value (--name=value).
            $parts = str_starts_with($parameter, '--')
                ? explode('=', substr($parameter, 2), 2)
                : [substr($parameter, 1)];
            $key   = $parts[0];
            $value = $parts[1] ?? null;
            if (($this->definition['strictOptions'] ?? false) && !array_key_exists($key, $this->definition['options'] ?? [])) {
                throw new ConsoleException('Unknown option: ' . explode('=', $parameter, 2)[0]);
            }

            if ($value === null && isset($parameters[$i + 1]) && !str_starts_with($parameters[$i + 1], '-')) {
                $value = $parameters[++$i];
            }

            $options[$key][] = $value ?? true;
            $i++;
        }

        // Argumente aus Definition zuweisen
        $definitionArgs = $this->definition['arguments'] ?? [];

        $argumentMap = [];
        $index       = 0;
        foreach ($definitionArgs as $name => $isOptional) {
            if (array_key_exists($index, $arguments)) {
                $argumentMap[$name] = $arguments[$index++];
            } elseif (!$isOptional) {
                throw new ConsoleException("Argument <$name> is required but missing.");
            } else {
                $argumentMap[$name] = null;
            }
        }

        if ($index < count($arguments)) {
            throw new ConsoleException("Too many arguments provided.");
        }

        $this->arguments = $argumentMap;

        // Optionen aus Definition zuweisen
        $definitionOpts = $this->definition['options'] ?? [];
        foreach ($options as $name => $values) {
            if (array_key_exists($name, $definitionOpts)) {
                $this->options[$name] = is_array($values)
                    ? (count($values) === 1 ? $values[0] : $values)
                    : $values;
            }
        }
    }

    public function getArgument(string $name): ?string
    {
        return $this->arguments[$name] ?? null;
    }

    public function getOption(string $name): string|array|bool|null
    {
        if (!isset($this->options[$name])) {
            return null;
        }

        $value = $this->options[$name];

        if (is_array($value)) {
            return count($value) === 1 ? $value[0] : $value;
        }

        return $value;
    }

    public function ask(string $message): string
    {
        echo $message . ' ';
        $input = trim(fgets(STDIN));
        if ($input !== '' && function_exists('readline_add_history')) {
            readline_add_history($input);
        }

        return $input;
    }

    public function isInteractive(): bool
    {
        return stream_isatty(STDIN);
    }

    /** Read a trimmed answer without adding it to readline history. */
    public function prompt(string $message, ?string $default = null, ?callable $validate = null, string $hint = 'Invalid input.'): string
    {
        while (true) {
            if ($this->isInteractive()) {
                fwrite(STDERR, $message . ($default === null ? '' : " [$default]") . ': ');
            }
            $line = fgets(STDIN);
            if ($line === false) {
                throw new ConsoleException('Input cancelled.');
            }
            $answer = trim($line);
            if ($answer === '' && $default !== null) {
                $answer = $default;
            }
            if ($validate === null || $validate($answer)) {
                return $answer;
            }
            if (!$this->isInteractive()) {
                throw new ConsoleException($hint);
            }
            fwrite(STDERR, $hint . PHP_EOL);
        }
    }

    public function confirm(string $message, bool $default = false): bool
    {
        $answer = $this->prompt(
            $message . ' (yes/no)',
            $default ? 'yes' : 'no',
            static fn(string $value): bool => in_array(strtolower($value), ['yes', 'y', 'no', 'n'], true),
            'Enter yes or no.',
        );

        return in_array(strtolower($answer), ['yes', 'y'], true);
    }

    /** @param array<int|string, string> $choices Keys are the accepted answers. */
    public function choice(string $message, array $choices, ?string $default = null): string
    {
        if (!$choices || ($default !== null && !array_key_exists($default, $choices))) {
            throw new ConsoleException('Provide choices and a valid default.');
        }
        if ($this->isInteractive()) {
            foreach ($choices as $key => $label) {
                fwrite(STDERR, "  $key  —  $label" . PHP_EOL);
            }
        }

        return $this->prompt(
            $message,
            $default,
            static fn(string $key): bool => array_key_exists($key, $choices),
            'Enter one of the listed keys.',
        );
    }

    public function secret(string $message): string
    {
        if (!$this->isInteractive()) {
            $line = fgets(STDIN);
            if ($line === false) {
                throw new ConsoleException('Input cancelled.');
            }

            return rtrim($line, "\r\n");
        }

        // Keep terminal restoration in the reader so an interrupt also restores echo.
        // Only the prompt is passed as an argument. The answer travels through a pipe.
        $reader = <<<'SH'
        state=$(stty -g) || exit 1
        trap 'stty "$state"; printf "\n" >&2' EXIT
        trap 'exit 1' INT TERM HUP
        stty -echo || exit 1
        printf '%s: ' "$1" >&2
        IFS= read -r answer || exit 1
        printf '%s' "$answer"
        SH;
        if (!function_exists('proc_open') || !is_executable('/bin/sh')) {
            throw new ConsoleException('Hidden terminal input is unavailable.');
        }
        $process = proc_open(['/bin/sh', '-c', $reader, 'secret', $message], [STDIN, ['pipe', 'w'], STDERR], $pipes);
        if (!is_resource($process)) {
            throw new ConsoleException('Cannot start hidden terminal input.');
        }
        $answer = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || $answer === false) {
            throw new ConsoleException('Hidden input failed or was cancelled.');
        }

        return $answer;
    }
}
