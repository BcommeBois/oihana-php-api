<?php

namespace oihana\api\commands\tests ;

use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\enums\Config;

use oihana\api\enums\Definition;

use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

use Throwable;

/**
 * E2E smoke test for the `[smtp]` configuration of `config.toml`.
 *
 * The command resolves the EXACT services the API sends mail through —
 * the {@see TransportInterface} and {@see MailerInterface} registered in
 * `definitions/@api/mail.php` — so a green run proves the live mailer
 * wiring works, not just that the DSN parses.
 *
 * Phases :
 *
 * | Phase | What it checks                                              |
 * |-------|-------------------------------------------------------------|
 * | 1     | `[smtp]` is present and the transport resolves from the DI  |
 * | 2     | The SMTP connection opens (host / port / TLS / credentials) |
 * | 3     | A real test email is sent — **only when `--to` is given**   |
 *
 * Phase 2 opens then immediately closes the connection (`start()` /
 * `stop()`), which performs the EHLO + STARTTLS + AUTH handshake without
 * delivering anything — the safe default that validates credentials
 * without spamming a mailbox.
 *
 * Usage :
 * ```shell
 * # Connection probe only (no email sent)
 * bun test:smtp
 *
 * # Connection probe + real delivery to a mailbox you control
 * bun test:smtp --to you@example.com
 * bun test:smtp --to you@example.com --subject "Prod SMTP check"
 * ```
 *
 * Exit code is `0` only when every executed phase passes.
 *
 * @package oihana\api\commands\tests
 * @author  Marc Alcaraz
 */
class TestSmtpCommand extends Kernel
{
    /**
     * Name of the `--subject` option overriding the test email subject.
     */
    public const string OPTION_SUBJECT = 'subject' ;

    /**
     * Name of the `--to` option holding the recipient of the real test email.
     */
    public const string OPTION_TO = 'to' ;

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->addOption( self::OPTION_TO      , 't' , InputOption::VALUE_REQUIRED , 'Recipient address — when set, a real test email is delivered.' ) ;
        $this->addOption( self::OPTION_SUBJECT , 's' , InputOption::VALUE_REQUIRED , 'Subject of the test email (defaults to a generated one).' ) ;
    }

    /**
     * Executes the current command.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( '[smtp] — Configuration Smoke Test' ) ;

        $config = $this->container->get( Definition::CONFIG ) ;
        $config = is_array( $config ) ? $config : [] ;

        $smtp = $config[ Config::SMTP ] ?? [] ;
        $smtp = is_array( $smtp ) ? $smtp : [] ;

        $errors = 0 ;
        $passed = 0 ;

        $this->displaySmtpConfig( $io , $smtp ) ;

        // -------------------- Phase 1 — transport resolves from the DI

        $io->section( 'Phase 1 — DI transport resolution' ) ;

        $transport = $this->container->get( TransportInterface::class ) ;

        [ $passed , $errors ] = $this->check
        (
            $io ,
            $transport instanceof TransportInterface ,
            '[smtp] configured — transport resolved from definitions/@api/mail.php' ,
            $passed ,
            $errors
        ) ;

        if( !( $transport instanceof TransportInterface ) )
        {
            $io->error( 'No SMTP transport could be built. Check the [smtp] section of config.toml (host/dsn missing).' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->writeln( '  <info>·</info> transport : <comment>' . get_class( $transport ) . '</comment>' ) ;

        // -------------------- Phase 2 — open the SMTP connection

        $io->section( 'Phase 2 — connection handshake' ) ;

        if( $transport instanceof SmtpTransport )
        {
            try
            {
                $transport->start() ;
                $transport->stop() ;

                [ $passed , $errors ] = $this->check( $io , true , 'SMTP connection opened (host / port / TLS / credentials accepted)' , $passed , $errors ) ;
            }
            catch( TransportExceptionInterface $e )
            {
                [ $passed , $errors ] = $this->check( $io , false , 'SMTP connection failed' , $passed , $errors ) ;
                $io->writeln( '    <comment>· ' . $e->getMessage() . '</comment>' ) ;
            }
        }
        else
        {
            $io->writeln( '  <comment>·</comment> non-SMTP transport — connection probe skipped (nothing to open).' ) ;
        }

        // -------------------- Phase 3 — real delivery (opt-in via --to)

        $io->section( 'Phase 3 — test delivery' ) ;

        $to = $input->getOption( self::OPTION_TO ) ;
        $to = is_string( $to ) ? trim( $to ) : '' ;

        if( $to === '' )
        {
            $io->writeln( '  <comment>·</comment> no <info>--to</info> recipient — delivery skipped. Pass <info>--to you@example.com</info> to send a real email.' ) ;
        }
        else
        {
            [ $passed , $errors ] = $this->sendTestEmail( $io , $smtp , $input , $to , $passed , $errors ) ;
        }

        // -------------------- Summary

        $io->writeln( '' ) ;

        if( $errors === 0 )
        {
            $io->success( "All $passed checks passed!" ) ;
        }
        else
        {
            $io->warning( "$passed passed, $errors failed" ) ;
        }

        return $this->endCommand( $input , $output , $errors === 0 ? ExitCode::SUCCESS : ExitCode::FAILURE , $timestamp ) ;
    }

    /**
     * Reports a single assertion to `$io` and returns the updated
     * `[ passed , errors ]` counters.
     *
     * @return array{0: int, 1: int} The updated `[ passed , errors ]`.
     */
    private function check( SymfonyStyle $io , mixed $condition , string $label , int $passed , int $errors ) :array
    {
        if( $condition )
        {
            $io->writeln( "  <info>✓</info> $label" ) ;
            return [ $passed + 1 , $errors ] ;
        }

        $io->writeln( "  <error>✗</error> $label" ) ;
        return [ $passed , $errors + 1 ] ;
    }

    /**
     * Prints the resolved `[smtp]` configuration, masking the password.
     *
     * @param array<array-key,mixed> $smtp The `[smtp]` configuration section.
     */
    private function displaySmtpConfig( SymfonyStyle $io , array $smtp ) :void
    {
        $io->section( 'Resolved [smtp] configuration' ) ;

        $hasPassword = isset( $smtp[ Config::PASSWORD ] ) && $smtp[ Config::PASSWORD ] !== '' ;

        $io->definitionList
        (
            [ Config::HOST      => $this->stringify( $smtp[ Config::HOST      ] ?? null ) ] ,
            [ Config::PORT      => $this->stringify( $smtp[ Config::PORT      ] ?? null ) ] ,
            [ Config::SECURE    => $this->stringify( $smtp[ Config::SECURE    ] ?? null ) ] ,
            [ Config::USERNAME  => $this->stringify( $smtp[ Config::USERNAME  ] ?? null ) ] ,
            [ Config::PASSWORD  => $hasPassword ? '••••••••' : '—' ] ,
            [ Config::FROM      => $this->stringify( $smtp[ Config::FROM      ] ?? null ) ] ,
            [ Config::FROM_NAME => $this->stringify( $smtp[ Config::FROM_NAME ] ?? null ) ] ,
            [ Config::DSN       => isset( $smtp[ Config::DSN ] ) ? '(explicit override set)' : '—' ] ,
        ) ;
    }

    /**
     * Stringifies a scalar config value for display, falling back to an
     * em-dash for `null` or non-scalar values.
     */
    private function stringify( mixed $value ) :string
    {
        return is_scalar( $value ) ? (string) $value : '—' ;
    }

    /**
     * Builds and sends a real test email through the live API mailer.
     *
     * Uses the raw {@see MailerInterface} (the same transport probed in
     * phase 2) rather than the templated `MailerService`, so the delivery
     * test does not depend on the Twig templates being installed.
     *
     * @param SymfonyStyle $io
     * @param array<array-key,mixed> $smtp The `[smtp]` configuration section.
     * @param InputInterface $input
     * @param string $to
     * @param int $passed
     * @param int $errors
     *
     * @return array{0: int, 1: int} The updated `[ passed , errors ]`.
     *
     * @throws DependencyException
     * @throws NotFoundException
     */
    private function sendTestEmail( SymfonyStyle $io , array $smtp , InputInterface $input , string $to , int $passed , int $errors ) :array
    {
        $mailer = $this->container->get( MailerInterface::class ) ;

        [ $passed , $errors ] = $this->check( $io , $mailer instanceof MailerInterface , 'MailerInterface resolved from the DI container' , $passed , $errors ) ;

        if( !( $mailer instanceof MailerInterface ) )
        {
            return [ $passed , $errors ] ;
        }

        $from = $smtp[ Config::FROM ] ?? null ;

        if( !is_string( $from ) || $from === '' )
        {
            [ $passed , $errors ] = $this->check( $io , false , '[smtp].from is set (required as the sender address)' , $passed , $errors ) ;
            return [ $passed , $errors ] ;
        }

        $fromName = $smtp[ Config::FROM_NAME ] ?? '' ;
        $fromName = is_string( $fromName ) ? $fromName : '' ;

        $host    = $this->stringify( $smtp[ Config::HOST ] ?? null ) ;
        $host    = $host !== '—' ? $host : 'config.toml' ;

        $subject = $input->getOption( self::OPTION_SUBJECT ) ;
        $subject = is_string( $subject ) && $subject !== '' ? $subject : 'SMTP smoke test — ' . $host ;

        $text = "This is an automated SMTP smoke test sent by the `test:smtp` console command.\n"
              . "If you received it, the [smtp] configuration of config.toml is working." ;

        $html = '<p>This is an automated SMTP smoke test sent by the <code>test:smtp</code> console command.</p>'
              . '<p>If you received it, the <strong>[smtp]</strong> configuration of <code>config.toml</code> is working.</p>' ;

        $email = new Email()
                ->from    ( new Address( $from , $fromName ) )
                ->to      ( new Address( $to ) )
                ->subject ( $subject )
                ->text    ( $text )
                ->html    ( $html ) ;
        try
        {
            $mailer->send( $email ) ;

            [ $passed , $errors ] = $this->check( $io , true , "test email delivered to <comment>$to</comment>" , $passed , $errors ) ;
        }
        catch( TransportExceptionInterface $e )
        {
            [ $passed , $errors ] = $this->check( $io , false , "test email delivery to $to failed" , $passed , $errors ) ;
            $io->writeln( '    <comment>· ' . $e->getMessage() . '</comment>' ) ;
        }
        catch( Throwable $e )
        {
            [ $passed , $errors ] = $this->check( $io , false , 'test email build / send raised an unexpected error' , $passed , $errors ) ;
            $io->writeln( '    <comment>· ' . $e->getMessage() . '</comment>' ) ;
        }

        return [ $passed , $errors ] ;
    }
}
