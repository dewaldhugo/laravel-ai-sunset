<?php

namespace App\Http\Controllers;

use Laravel\Ai\Embeddings;
use Laravel\Ai\Image;

class EmbeddingController
{
    public function embed(): mixed
    {
        return Embeddings::for(['hello'])->generate();
    }

    public function picture(): mixed
    {
        return Image::of('a cat')->generate();
    }
}
