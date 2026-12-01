<?php

declare(strict_types=1);

namespace Kirago\Routify\Commands;

use Illuminate\Console\Command;
use Kirago\Routify\Support\Doctor;
use Kirago\Routify\Support\Finding;
use Symfony\Component\Console\Output\OutputInterface;

final class DoctorCommand extends Command
{
    public const JSON_SCHEMA = 1;

    /** @var string */
    protected $signature = 'routify:doctor
        {--json : Output machine-readable JSON (schema 1)}
        {--strict : Exit with a failure code on warnings too}';

    /** @var string */
    protected $description = 'Diagnose the Routify configuration, the discovered route files and the discovery cache.';

    public function handle(Doctor $doctor): int
    {
        $findings = $doctor->diagnose();

        $errors = count(array_filter($findings, fn (Finding $f): bool => $f->level === Finding::ERROR));
        $warnings = count(array_filter($findings, fn (Finding $f): bool => $f->level === Finding::WARNING));
        $infos = count($findings) - $errors - $warnings;

        $status = match (true) {
            $errors > 0 => 'error',
            $warnings > 0 => 'warning',
            default => 'ok',
        };

        if ($this->option('json')) {
            $this->output->writeln(json_encode([
                'schema' => self::JSON_SCHEMA,
                'status' => $status,
                'checks' => array_map(fn (Finding $f): array => $f->toArray(), $findings),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        } else {
            $this->renderText($findings, $errors, $warnings, $infos);
        }

        return $errors > 0 || ($warnings > 0 && $this->option('strict'))
            ? self::FAILURE
            : self::SUCCESS;
    }

    /**
     * @param  list<Finding>  $findings
     */
    private function renderText(array $findings, int $errors, int $warnings, int $infos): void
    {
        if ($findings === []) {
            $this->components->info('Routify configuration looks healthy.');

            return;
        }

        foreach ($findings as $finding) {
            $message = $finding->stack !== null
                ? sprintf('[%s] %s', $finding->stack, $finding->message)
                : $finding->message;

            if ($finding->files !== []) {
                $message .= ' ('.implode(', ', $finding->files).')';
            }

            match ($finding->level) {
                Finding::ERROR => $this->components->error($message),
                Finding::WARNING => $this->components->warn($message),
                default => $this->components->info($message),
            };
        }

        $this->line(sprintf('%d error(s), %d warning(s), %d info.', $errors, $warnings, $infos));
    }
}
