<?php

namespace TmodLoaderManager;

use DomainException;

/** A refusal with a reason for the user. It keeps the key, because the queue does not know the language of the reader. */
final class Problem extends DomainException
{
    public function __construct(private readonly string $key, private readonly array $replace = [])
    {
        parent::__construct(self::text($this->data()));
    }

    /** @return array{key: string, replace: array} */
    public function data(): array
    {
        return ['key' => $this->key, 'replace' => $this->replace];
    }

    public static function text(?array $data): ?string
    {
        return $data === null ? null : trans('tmodloader-manager::errors.'.$data['key'], $data['replace']);
    }
}
