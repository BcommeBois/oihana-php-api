<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaSharePhrases ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaSharePhrases} : what a share lets someone do, in full sentences.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaSharePhrases::class )]
final class MediaSharePhrasesTest extends TestCase
{
    /**
     * The rights, and a few words of what is said to who holds them, then to someone else.
     *
     * @return iterable<string, array{0: string, 1: string, 2: bool, 3: bool, 4: string, 5: string}>
     */
    public static function rights() :iterable
    {
        yield 'a folder to view' => [ 'folder' , 'view' , false , false , 'Vous pouvez ouvrir et télécharger ses fichiers.' , 'Cette personne peut ouvrir et télécharger ses fichiers.' ] ;
        yield 'a folder to contribute to' => [ 'folder' , 'contribute' , false , false , 'Vous pouvez ouvrir et télécharger ses fichiers, en ajouter et modifier les vôtres.' , 'Cette personne peut ouvrir et télécharger ses fichiers, en ajouter et modifier les siens.' ] ;
        yield 'a folder to manage' => [ 'folder' , 'manage' , false , false , 'Vous pouvez tout y faire : ajouter, modifier, déplacer, mettre à la corbeille et partager.' , 'Cette personne peut tout y faire : ajouter, modifier, déplacer, mettre à la corbeille et partager.' ] ;
        yield 'every file of a folder' => [ 'folder' , 'contribute' , true , false , 'Vous pouvez ouvrir et télécharger ses fichiers, en ajouter, et les modifier ou les mettre à la corbeille, même ceux des autres.' , 'Cette personne peut ouvrir et télécharger ses fichiers, en ajouter, et les modifier ou les mettre à la corbeille, même ceux des autres.' ] ;
        yield 'a folder to share in turn' => [ 'folder' , 'contribute' , false , true , 'Vous pouvez ouvrir et télécharger ses fichiers, en ajouter et modifier les vôtres. Vous pouvez aussi partager ce dossier.' , 'Cette personne peut ouvrir et télécharger ses fichiers, en ajouter et modifier les siens. Elle peut aussi partager ce dossier.' ] ;
        yield 'a media to view' => [ 'media' , 'view' , false , false , 'Vous pouvez l’ouvrir et le télécharger.' , 'Cette personne peut l’ouvrir et le télécharger.' ] ;
        yield 'a media, both options' => [ 'media' , 'contribute' , true , true , 'Vous pouvez l’ouvrir, le télécharger, le modifier et le mettre à la corbeille. Vous pouvez aussi le partager.' , 'Cette personne peut l’ouvrir, le télécharger, le modifier et le mettre à la corbeille. Elle peut aussi le partager.' ] ;
        yield 'the options count with contribute only' => [ 'media' , 'view' , true , true , 'Vous pouvez l’ouvrir et le télécharger.' , 'Cette personne peut l’ouvrir et le télécharger.' ] ;
        yield 'an unknown role' => [ 'folder' , 'unknown' , false , false , '' , '' ] ;
        yield 'an unknown type' => [ 'unknown' , 'view' , false , false , '' , '' ] ;
    }

    #[DataProvider( 'rights' )]
    public function testTheSentencesSayWhatTheShareGives( string $type , string $role , bool $allFiles , bool $canShare , string $own , string $theirs ) :void
    {
        $phrases = new MediaSharePhrases() ;

        $this->assertSame( $own    , $phrases->own   ( $type , $role , $allFiles , $canShare ) ) ;
        $this->assertSame( $theirs , $phrases->theirs( $type , $role , $allFiles , $canShare ) ) ;
    }

    public function testTheSentencesMayBeOthers() :void
    {
        $phrases = new MediaSharePhrases( [ 'folder' => [ 'view' => 'You may open its files.' ] ] , [] ) ;

        $this->assertSame( 'You may open its files.' , $phrases->own( 'folder' , 'view' ) ) ;
        $this->assertSame( '' , $phrases->theirs( 'folder' , 'view' ) ) ;
    }
}
