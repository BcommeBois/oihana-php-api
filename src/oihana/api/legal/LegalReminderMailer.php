<?php

namespace oihana\api\legal ;

use Throwable ;

use oihana\api\mail\enums\MailVariable ;
use oihana\enums\Char ;
use oihana\medias\interfaces\MediaMailer ;
use oihana\medias\traits\MediaMailTrait ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\legal\LegalDocument ;
use xyz\oihana\schema\legal\LegalDocumentVersion ;

/**
 * Tells a person, by mail, which texts wait for them : their titles, what changed since the last time they answered, the date they
 * are asked to answer by, and a link that opens the application.
 *
 * What the texts say is not in the mail, and nobody answers from it : one answers in the application, after reading. The mail does
 * not tell who asked for it either.
 *
 * ```php
 * $mailer = new LegalReminderMailer( $mailerService , 'https://app.example.org' , variables : [ 'companyName' => 'Acme' ] ) ;
 *
 * $mailer->send( $person , $agreements->pending( '4242' , $roles , 'fr' ) ) ;
 * ```
 *
 * The template ({@see self::TEMPLATE} by default) reads `documents`, each with its `title`, `summary` and `deadline` (empty when
 * there is none), then `openUrl`, `firstName`, `lastName`, `email`, and the variables given to every mail.
 *
 * @package oihana\api\legal
 * @author  Marc Alcaraz
 */
final readonly class LegalReminderMailer
{
    /**
     * Creates the mailer.
     *
     * @param MediaMailer           $mailer    Renders the template and sends it.
     * @param string                $openUrl   The address of the application, where the texts that wait are shown.
     * @param string                $template  The name of the template.
     * @param string                $subject   The subject for a single text.
     * @param string                $subjects  The subject for several ones : `%d` is their number.
     * @param string                $locale    The locale the dates are written in.
     * @param string|null           $timezone  The timezone the dates are written in ; that of PHP when null.
     * @param array<string, string> $variables The variables of every mail : `logoUrl`, `companyName`, `supportEmail`.
     */
    public function __construct
    (
        private MediaMailer $mailer ,
        private string      $openUrl ,
        private string      $template  = self::TEMPLATE ,
        private string      $subject   = self::SUBJECT ,
        private string      $subjects  = self::SUBJECTS ,
        private string      $locale    = self::LOCALE ,
        private ?string     $timezone  = null ,
        private array       $variables = []
    )
    {
    }

    use MediaMailTrait ;

    /**
     * The locale the dates are written in, by default.
     */
    public const string LOCALE = 'fr_FR' ;

    /**
     * The subject for a single text, by default.
     */
    public const string SUBJECT = "1 texte à lire dans l'application" ;

    /**
     * The subject for several texts, by default.
     */
    public const string SUBJECTS = "%d textes à lire dans l'application" ;

    /**
     * The name of the template, by default.
     */
    public const string TEMPLATE = 'legal-reminder' ;

    /**
     * Sends the mail of a reminder.
     *
     * @param object       $person    The account : its address and its names.
     * @param list<object> $documents The texts that wait, in one language, as {@see LegalAgreements::pending()} gives them.
     *
     * @return void
     *
     * @throws Throwable When the mail does not leave.
     */
    public function send( object $person , array $documents ) :void
    {
        $count = count( $documents ) ;
        $email = self::string( $person->{ Schema::EMAIL       } ?? null ) ;
        $first = self::string( $person->{ Schema::GIVEN_NAME  } ?? null ) ;
        $last  = self::string( $person->{ Schema::FAMILY_NAME } ?? null ) ;

        $this->mailer->sendTemplate
        (
            to        : $email ,
            subject   : $count === 1 ? $this->subject : sprintf( $this->subjects , $count ) ,
            template  : $this->template ,
            variables :
            [
                ...$this->variables ,
                MailVariable::DOCUMENTS  => array_map( $this->describe( ... ) , $documents ) ,
                MailVariable::EMAIL      => $email ,
                MailVariable::FIRST_NAME => $first ,
                MailVariable::LAST_NAME  => $last ,
                MailVariable::OPEN_URL   => $this->openUrl ,
            ] ,
            toName    : trim( $first . Char::SPACE . $last ) ?: null
        ) ;
    }

    /**
     * Writes a text for the template. What changed is told to who answered before : to the others, everything is new.
     *
     * @param object $document The text, with its version in force.
     *
     * @return array<string, string>
     */
    private function describe( object $document ) :array
    {
        $version = $document->{ LegalDocument::CURRENT_VERSION } ;
        $end     = self::string( $version->{ LegalDocumentVersion::DEADLINE       } ?? null ) ;
        $known   = ( $document->{ LegalDocument::AGREEMENT } ?? null ) !== null ;
        $summary = self::string( $version->{ LegalDocumentVersion::CHANGE_SUMMARY } ?? null ) ;

        return
        [
            MailVariable::DEADLINE => self::dayOf( $end , $this->locale , $this->timezone ) ,
            MailVariable::SUMMARY  => $known ? $summary : Char::EMPTY ,
            MailVariable::TITLE    => self::string( $document->{ Schema::ALTERNATE_NAME } ?? null ) ,
        ] ;
    }
}
