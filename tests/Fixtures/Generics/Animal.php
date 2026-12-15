<?php

declare(strict_types=1);

namespace TypePHP\Lang\Tests\Fixtures\Generics;

class Animal
{
    public function __construct(
        public string $name,
    ) {
    }
}
