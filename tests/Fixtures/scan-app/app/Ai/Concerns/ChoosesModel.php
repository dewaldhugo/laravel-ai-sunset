<?php

namespace App\Ai\Concerns;

trait ChoosesModel
{
    public function model(): string
    {
        return 'claude-sonnet-5-5';
    }
}
