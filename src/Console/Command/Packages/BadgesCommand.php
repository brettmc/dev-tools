<?php

declare(strict_types=1);

namespace OpenTelemetry\DevTools\Console\Command\Packages;

use InvalidArgumentException;
use OpenTelemetry\DevTools\Console\Command\BaseCommand;
use OpenTelemetry\DevTools\Package\Badges\Badges;
use OpenTelemetry\DevTools\Package\Badges\Packages;
use OpenTelemetry\DevTools\Util\MarkedBlock;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes each split package's CI and coverage badges into its README, and a table of every package into the
 * root README.
 *
 * The badges go between `<!-- package-badges:start -->` and `<!-- package-badges:end -->` in each package's
 * README.md, and the table between `<!-- package-table:start -->` and `<!-- package-table:end -->` in the root's.
 */
class BadgesCommand extends BaseCommand
{
    public const NAME = 'packages:badges';
    private const PACKAGE_BLOCK = 'package-badges';
    private const TABLE_BLOCK = 'package-table';

    public function __construct()
    {
        parent::__construct(self::NAME);
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->setDescription("Write each split package's CI and coverage badges, and the root README's table of them")
            ->addOption('path', null, InputOption::VALUE_OPTIONAL, 'path to a monorepo checkout (default: working directory)')
            ->addOption('workflow', null, InputOption::VALUE_REQUIRED, "the workflow file the CI badge shows. {slug} is the package's name, in lower case with / as -", 'php.yml')
            ->addOption('coverage', null, InputOption::VALUE_REQUIRED, sprintf('how Codecov tells the packages apart: %s, uploaded per package, or %s, from codecov.yml', Badges::FLAG, Badges::COMPONENT), Badges::FLAG)
            ->addOption('write', null, InputOption::VALUE_NONE, 'write the text between the markers')
            ->addOption('check', null, InputOption::VALUE_NONE, 'fail if the text between the markers is out of date')
        ;
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->registerInputAndOutput($input, $output);
        $path = $this->checkoutPath($input->getOption('path'));
        if ($path === null) {
            return Command::FAILURE;
        }
        $write = (bool) $input->getOption('write');
        $check = (bool) $input->getOption('check');
        if ($write && $check) {
            return $this->fail('--write and --check cannot be used together');
        }

        try {
            $coverage = (string) $input->getOption('coverage');
            $packages = Packages::read($path, $coverage);
            $badges = new Badges($packages->repository, (string) $input->getOption('workflow'), $coverage);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        if (!$write && !$check) {
            $table = new Table($output);
            $table->setHeaders(['Package', 'Coverage']);
            foreach ($packages->list as $package) {
                $table->addRow([$package->name, $package->coverage === null ? 'not measured' : "{$coverage} {$package->coverage}"]);
            }
            $table->render();

            return Command::SUCCESS;
        }

        $blocks = [];
        foreach ($packages->list as $package) {
            $blocks["{$package->prefix}/README.md"] = [self::PACKAGE_BLOCK, $badges->block($package), 'where the badges go'];
        }
        $blocks['README.md'] = [self::TABLE_BLOCK, $badges->table($packages->list), 'where the table goes'];

        $problems = $packages->problems;
        $updates = [];
        foreach ($blocks as $file => [$block, $content, $where]) {
            try {
                $updated = $this->updated($path, $file, $block, $content, $where);
            } catch (RuntimeException $e) {
                $problems[] = $e->getMessage();

                continue;
            }
            if ($updated !== null) {
                $updates[$file] = $updated;
            }
        }

        //nothing is written while any file has a problem, so a fix and a rerun of --write start from the same tree
        foreach ($problems as $problem) {
            $this->fail($problem);
        }
        if ($problems !== []) {
            return Command::FAILURE;
        }

        foreach ($updates as $file => $text) {
            if (!$write) {
                $output->writeln('<error>' . OutputFormatter::escape($file) . ' is out of date</error>');

                continue;
            }
            if (@file_put_contents("{$path}/{$file}", $text) === false) {
                return $this->fail("Could not write {$file}");
            }
            $output->writeln('Updated ' . OutputFormatter::escape($file));
        }
        if ($updates !== [] && !$write) {
            $output->writeln('Run <info>' . OutputFormatter::escape($this->writeCommand($input)) . '</info> to update them.');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * The command that writes what --check found out of date: the same checkout, workflow and coverage.
     */
    private function writeCommand(InputInterface $input): string
    {
        $options = [];
        foreach (['path', 'workflow', 'coverage'] as $name) {
            $value = $input->getOption($name);
            if ($value !== null) {
                $options[] = "--{$name}=" . escapeshellarg((string) $value);
            }
        }

        return implode(' ', ['otel', self::NAME, ...$options, '--write']);
    }

    /**
     * The file's text with the block replaced, or null when it is up to date.
     *
     * @throws RuntimeException naming the file, when it is missing or its markers are
     */
    private function updated(string $path, string $file, string $block, string $content, string $where): ?string
    {
        $text = is_file("{$path}/{$file}") ? file_get_contents("{$path}/{$file}") : false;
        if ($text === false) {
            throw new RuntimeException("{$file} not found");
        }

        try {
            $updated = MarkedBlock::replace($text, $block, $content);
        } catch (RuntimeException $e) {
            throw new RuntimeException("{$file}: {$e->getMessage()}", 0, $e);
        }
        if ($updated === null) {
            throw new RuntimeException("{$file} has no {$block} block. Add <!-- {$block}:start --> and <!-- {$block}:end --> {$where}");
        }

        return $updated === $text ? null : $updated;
    }
}
