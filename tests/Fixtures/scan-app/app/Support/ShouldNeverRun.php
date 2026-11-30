<?php

// If the scanner ever ran this file, it would create a marker file and throw.
file_put_contents(__DIR__.'/ran.marker', 'the scanner ran project code');

throw new RuntimeException('The scanner must never run project code.');
