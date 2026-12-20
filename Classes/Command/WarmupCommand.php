<?php

declare(strict_types=1);

namespace WapplerSystems\Commerce\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use WapplerSystems\Commerce\Warmup\WarmupFetcher;
use WapplerSystems\Commerce\Warmup\WarmupUrlCollector;

/**
 * Fills the page cache after it was emptied (deploy, import, cache:flush, an hourly demo reset), so the first
 * visitors do not wait for every page to be rendered. Fetches every page and product page of the site(s) in all
 * languages over HTTP – the way a visitor without login opens them (see WarmupUrlCollector for what is left out).
 *
 * The server must reach its own public address. Exit code 1 when a URL answered with an error or not at all, so a
 * cron job reports it: a page that fails here fails for visitors too.
 */
#[AsCommand(name: 'wscommerce:warmup', description: 'Fetches all pages and product pages once so the page cache is filled')]
final class WarmupCommand extends Command
{
    public function __construct(
        private readonly SiteFinder $siteFinder,
        private readonly WarmupUrlCollector $collector,
        private readonly WarmupFetcher $fetcher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('site', null, InputOption::VALUE_REQUIRED, 'Only this site (identifier); default: all sites');
        $this->addOption('language', null, InputOption::VALUE_REQUIRED, 'Only this language (id)');
        $this->addOption('no-products', null, InputOption::VALUE_NONE, 'Pages only, no product pages');
        $this->addOption('concurrency', 'c', InputOption::VALUE_REQUIRED, 'Requests at the same time', '4');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'At most this many URLs (0 = all)', '0');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'List the URLs, fetch nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $sites = $input->getOption('site') !== null
            ? [$this->siteFinder->getSiteByIdentifier((string)$input->getOption('site'))]
            : array_values(array_filter($this->siteFinder->getAllSites(), static fn($site) => $site instanceof Site));
        $language = $input->getOption('language') !== null ? (int)$input->getOption('language') : null;
        $urls = [];
        foreach ($sites as $site) {
            foreach ($this->collector->collect($site, $language, !$input->getOption('no-products')) as $entry) {
                $urls[$entry['url']] = true;
            }
        }
        $urls = array_keys($urls);
        $limit = (int)$input->getOption('limit');
        if ($limit > 0) {
            $urls = array_slice($urls, 0, $limit);
        }
        if ($input->getOption('dry-run')) {
            foreach ($urls as $url) {
                $output->writeln($url);
            }
            $output->writeln(sprintf('%d URL(s).', count($urls)), OutputInterface::VERBOSITY_VERBOSE);
            return Command::SUCCESS;
        }

        $start = microtime(true);
        $statuses = [];
        $failed = [];
        $times = [];
        $this->fetcher->fetch($urls, (int)$input->getOption('concurrency'), static function (string $url, int $status, float $seconds, string $error) use ($output, &$statuses, &$failed, &$times): void {
            $statuses[$status] = ($statuses[$status] ?? 0) + 1;
            $times[$url] = $seconds;
            if ($status === 0 || $status >= 400) {
                $failed[] = sprintf('  %s %s%s', $status === 0 ? 'no answer' : $status, $url, $error !== '' ? ' – ' . $error : '');
            }
            $output->writeln(sprintf('%s %.2fs %s', $status ?: '---', $seconds, $url), OutputInterface::VERBOSITY_VERBOSE);
        });
        ksort($statuses);
        arsort($times);
        $output->writeln(sprintf(
            '%d URL(s) fetched in %.1f s (%s).',
            count($urls),
            microtime(true) - $start,
            implode(', ', array_map(static fn(int $status, int $count) => sprintf('%s: %d', $status ?: 'no answer', $count), array_keys($statuses), $statuses)) ?: 'none',
        ));
        if ($times !== [] && $output->isVerbose()) {
            $output->writeln('Slowest:');
            foreach (array_slice($times, 0, 5, true) as $url => $seconds) {
                $output->writeln(sprintf('  %.2fs %s', $seconds, $url));
            }
        }
        if ($failed !== []) {
            $output->writeln('<error>Failed:</error>');
            $output->writeln($failed);
            return Command::FAILURE;
        }
        return Command::SUCCESS;
    }
}
