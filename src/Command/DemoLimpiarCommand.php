<?php

namespace App\Command;

use App\Service\DemoService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Tarea programada (cron, cada hora): borra las tiendas de ejemplo de "Probar
 * sin registrarme" de visitantes que cerraron sin tocar "Salir".
 * app:demo:reiniciar queda como alias para el cron que ya estaba instalado.
 */
class DemoLimpiarCommand extends Command
{
    protected static $defaultName = 'app:demo:limpiar';
    protected static $defaultDescription = 'Borra las tiendas de ejemplo de "Probar sin registrarme" con más de unas horas';

    public function __construct(private DemoService $demo)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setAliases(['app:demo:reiniciar']);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $borradas = $this->demo->limpiar();
        $output->writeln("Tiendas de ejemplo borradas: $borradas.");
        return Command::SUCCESS;
    }
}
