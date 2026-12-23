<?php

namespace tests\oihana\api\medias\controllers\traits ;

use org\schema\Thing ;

/**
 * The class of a resource of the tests, `shops`, that shows its media : a field that is not read is not initialised.
 *
 * @package tests\oihana\api\medias\controllers\traits
 * @author  Marc Alcaraz
 */
final class Shop extends Thing
{
    /**
     * The media of its cover.
     *
     * @var array<string, mixed>|null
     */
    public ?array $cover ;

    /**
     * Its photos.
     *
     * @var list<array<string, mixed>>|null
     */
    public ?array $photos ;
}
