<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpKernel\KernelInterface;

/** Runs a console command in this process (the doctor and the audit verification of the Privacy tab). */
final readonly class ConsoleRunner
{
    public function __construct(private ?KernelInterface $kernel = null) {}


    /**
     * @param array<string, mixed> $input
     *
     * @return array{0: int, 1: string} the exit code and the output
     */
    public function run(array $input): array
    {
        if ($this->kernel === null) {
            return [1, 'no kernel'];
        }
        $app = new Application($this->kernel);
        $app->setAutoExit(false);
        $out = new BufferedOutput();
        $code = $app->run(new ArrayInput($input + ['--no-interaction' => true]), $out);

        return [$code, $out->fetch()];
    }
}
