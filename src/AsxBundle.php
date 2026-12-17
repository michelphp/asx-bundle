<?php

namespace Michel\AsxBundle;

use Symfony\Component\HttpKernel\Bundle\Bundle;

final class AsxBundle extends Bundle
{
    public function getPath(): string
    {
        return \dirname(__DIR__);
    }
}
