<?php

namespace oihana\api\medias ;

/**
 * Where the photo of a person is found when the media library holds none ({@see MediaPortraits}) : the account he signs in
 * with, for instance.
 *
 * It gives addresses, never files : the photo stays where it is, and is read from there.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
interface MediaPortraitFallback
{
    /**
     * Returns the address of the photo of several persons, read at once.
     *
     * @param list<string> $persons The keys of the persons.
     *
     * @return array<array-key, string> The addresses, by the key of the person ; a person without a photo is left out.
     */
    public function addresses( array $persons ) :array ;
}
