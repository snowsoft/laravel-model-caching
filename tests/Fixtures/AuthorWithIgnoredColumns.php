<?php

declare(strict_types=1);

namespace GeneaLabs\LaravelModelCaching\Tests\Fixtures;

class AuthorWithIgnoredColumns extends Author
{
    protected $table = 'authors';

    /** @var array<int, string> */
    protected array $cacheFlushIgnoreColumns = ['name', 'updated_at'];
}
