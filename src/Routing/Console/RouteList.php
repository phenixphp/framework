<?php

declare(strict_types=1);

namespace Phenix\Routing\Console;

use Phenix\App;
use Phenix\Routing\CompiledRoute;
use Phenix\Routing\Router;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function is_string;

class RouteList extends Command
{
    /**
     * @var string
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.PropertyTypeHint
     */
    protected static $defaultName = 'route:list';

    /**
     * @var string
     *
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.PropertyTypeHint
     */
    protected static $defaultDescription = 'List all registered routes';

    protected function configure(): void
    {
        $this->setHelp('List routes in registration order. Use -v to show middleware and parameters.')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Filter by route name (supports partial match)')
            ->addOption('method', null, InputOption::VALUE_REQUIRED, 'Filter by HTTP method')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Filter by path (supports partial match)')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output routes as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var Router $router */
        $router = App::make(Router::class);

        try {
            $routes = $router->snapshot()->routes;
        } catch (Throwable $error) {
            $stderr = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $stderr->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);

            return Command::FAILURE;
        }

        $name = (string) $input->getOption('name');
        $method = (string) $input->getOption('method');
        $path = (string) $input->getOption('path');
        $routes = array_values(array_filter($routes, static fn (CompiledRoute $route): bool =>
            ($method === '' || strcasecmp($route->method->value, $method) === 0)
            && str_contains($route->name, $name)
            && str_contains($route->path, $path)));

        if ($input->getOption('json')) {
            $this->renderJson($output, $routes);
        } else {
            $this->renderTable($output, $routes);
        }

        return Command::SUCCESS;
    }

    /** @param list<CompiledRoute> $routes */
    private function renderJson(OutputInterface $output, array $routes): void
    {
        $json = array_map(fn (CompiledRoute $route): array => [
            'method' => $route->method->value,
            'path' => $route->path,
            'name' => $route->name === '' ? null : $route->name,
            'middlewares' => $this->middlewareNames($route),
            'params' => $route->template->params,
            'action' => $route->action(),
            'constraints' => (object) $route->template->constraints,
        ], $routes);

        $output->writeln(json_encode($json, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    }

    /** @param list<CompiledRoute> $routes */
    private function renderTable(OutputInterface $output, array $routes): void
    {
        $table = new Table($output);
        $headers = ['Method', 'Path', 'Name', 'Action'];

        if ($output->isVerbose()) {
            array_push($headers, 'Middleware', 'Params');
        }

        $table->setHeaders($headers);

        foreach ($routes as $route) {
            $row = [$route->method->value, $route->path, $route->name, $this->shortName($route->action())];

            if ($output->isVerbose()) {
                $row[] = implode(', ', array_map($this->shortName(...), $this->middlewareNames($route)));
                $row[] = implode(', ', $route->template->params);
            }

            $table->addRow($row);
        }

        $table->render();
    }

    /** @return list<string> */
    private function middlewareNames(CompiledRoute $route): array
    {
        return array_map(fn ($item): string => is_string($item) ? $item : $item::class, $route->middlewares);
    }

    private function shortName(string $name): string
    {
        return basename(str_replace('\\', '/', $name));
    }
}
