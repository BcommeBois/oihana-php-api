<?php

namespace oihana\api\medias ;

use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaShareRole ;
use oihana\enums\Char ;

/**
 * Says, in full sentences, what a share lets someone do : to himself (« Vous pouvez… »), or about someone else (« Cette
 * personne peut… »).
 *
 * The sentences follow {@see MediaAccess} : they never say less than the share gives, nor more.
 *
 * ```php
 * $phrases = new MediaSharePhrases() ;
 *
 * $phrases->own( 'folder' , 'view' ) ;                     // « Vous pouvez ouvrir et télécharger ses fichiers. »
 * $phrases->own( 'folder' , 'contribute' , true , true ) ; // the files of the others too, and to share it in turn
 * $phrases->theirs( 'folder' , 'manage' ) ;                // « Cette personne peut tout y faire : … »
 * ```
 *
 * Each table is read by type of object ({@see MediaShareObject}), then by role ({@see MediaShareRole}) ; two more keys
 * hold the options of `contribute` : {@see MediaShareField::ALL_FILES}, said instead of the role, and
 * {@see MediaShareField::CAN_SHARE}, said after it.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaSharePhrases
{
    /**
     * Creates the sentences.
     *
     * @param array<string, array<string, string>> $own    The sentences said to who holds the share.
     * @param array<string, array<string, string>> $theirs The sentences said to someone else.
     */
    public function __construct
    (
        private array $own    = self::OWN ,
        private array $theirs = self::THEIRS
    )
    {
    }

    /**
     * The sentences said to who holds the share, by default.
     */
    public const array OWN =
    [
        MediaShareObject::FOLDER =>
        [
            MediaShareRole::VIEW       => 'Vous pouvez ouvrir et télécharger ses fichiers.' ,
            MediaShareRole::CONTRIBUTE => 'Vous pouvez ouvrir et télécharger ses fichiers, en ajouter et modifier les vôtres.' ,
            MediaShareRole::MANAGE     => 'Vous pouvez tout y faire : ajouter, modifier, déplacer, mettre à la corbeille et partager.' ,
            MediaShareField::ALL_FILES => 'Vous pouvez ouvrir et télécharger ses fichiers, en ajouter, et les modifier ou les mettre à la corbeille, même ceux des autres.' ,
            MediaShareField::CAN_SHARE => 'Vous pouvez aussi partager ce dossier.' ,
        ] ,
        MediaShareObject::MEDIA =>
        [
            MediaShareRole::VIEW       => 'Vous pouvez l’ouvrir et le télécharger.' ,
            MediaShareRole::CONTRIBUTE => 'Vous pouvez l’ouvrir et le télécharger.' ,
            MediaShareRole::MANAGE     => 'Vous pouvez tout faire : l’ouvrir, le télécharger, le modifier, le mettre à la corbeille et le partager.' ,
            MediaShareField::ALL_FILES => 'Vous pouvez l’ouvrir, le télécharger, le modifier et le mettre à la corbeille.' ,
            MediaShareField::CAN_SHARE => 'Vous pouvez aussi le partager.' ,
        ] ,
    ] ;

    /**
     * The sentences said to someone else, by default.
     */
    public const array THEIRS =
    [
        MediaShareObject::FOLDER =>
        [
            MediaShareRole::VIEW       => 'Cette personne peut ouvrir et télécharger ses fichiers.' ,
            MediaShareRole::CONTRIBUTE => 'Cette personne peut ouvrir et télécharger ses fichiers, en ajouter et modifier les siens.' ,
            MediaShareRole::MANAGE     => 'Cette personne peut tout y faire : ajouter, modifier, déplacer, mettre à la corbeille et partager.' ,
            MediaShareField::ALL_FILES => 'Cette personne peut ouvrir et télécharger ses fichiers, en ajouter, et les modifier ou les mettre à la corbeille, même ceux des autres.' ,
            MediaShareField::CAN_SHARE => 'Elle peut aussi partager ce dossier.' ,
        ] ,
        MediaShareObject::MEDIA =>
        [
            MediaShareRole::VIEW       => 'Cette personne peut l’ouvrir et le télécharger.' ,
            MediaShareRole::CONTRIBUTE => 'Cette personne peut l’ouvrir et le télécharger.' ,
            MediaShareRole::MANAGE     => 'Cette personne peut tout faire : l’ouvrir, le télécharger, le modifier, le mettre à la corbeille et le partager.' ,
            MediaShareField::ALL_FILES => 'Cette personne peut l’ouvrir, le télécharger, le modifier et le mettre à la corbeille.' ,
            MediaShareField::CAN_SHARE => 'Elle peut aussi le partager.' ,
        ] ,
    ] ;

    /**
     * Says to who holds a share what it lets him do.
     *
     * @param string $type     The type of the object, one of {@see MediaShareObject}.
     * @param string $role     The role, one of {@see MediaShareRole}.
     * @param bool   $allFiles Whether it reaches the files of the others.
     * @param bool   $canShare Whether he may share in turn.
     *
     * @return string Empty for a type or a role without a sentence.
     */
    public function own( string $type , string $role , bool $allFiles = false , bool $canShare = false ) :string
    {
        return self::say( $this->own[ $type ] ?? [] , $role , $allFiles , $canShare ) ;
    }

    /**
     * Says to someone else what a share lets its holder do.
     *
     * @param string $type     The type of the object, one of {@see MediaShareObject}.
     * @param string $role     The role, one of {@see MediaShareRole}.
     * @param bool   $allFiles Whether it reaches the files of the others.
     * @param bool   $canShare Whether he may share in turn.
     *
     * @return string Empty for a type or a role without a sentence.
     */
    public function theirs( string $type , string $role , bool $allFiles = false , bool $canShare = false ) :string
    {
        return self::say( $this->theirs[ $type ] ?? [] , $role , $allFiles , $canShare ) ;
    }

    /**
     * Joins the sentence of the role and that of the right to share. The options count with `contribute` only, as in a
     * share.
     *
     * @param array<string, string> $sentences The sentences of the type of object.
     * @param string                $role      The role.
     * @param bool                  $allFiles  Whether it reaches the files of the others.
     * @param bool                  $canShare  Whether its holder may share in turn.
     *
     * @return string
     */
    private static function say( array $sentences , string $role , bool $allFiles , bool $canShare ) :string
    {
        $contributes = $role === MediaShareRole::CONTRIBUTE ;
        $sentence    = $sentences[ $contributes && $allFiles ? MediaShareField::ALL_FILES : $role ] ?? Char::EMPTY ;
        $sharing     = $contributes && $canShare ? ( $sentences[ MediaShareField::CAN_SHARE ] ?? Char::EMPTY ) : Char::EMPTY ;

        return trim( $sentence . Char::SPACE . $sharing ) ;
    }
}
