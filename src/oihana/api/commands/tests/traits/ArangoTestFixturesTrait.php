<?php

namespace oihana\api\commands\tests\traits ;

use Throwable ;

use Symfony\Component\Console\Style\SymfonyStyle ;

use org\schema\constants\Prop ;

/**
 * Seeds and sweeps the throwaway ArangoDB fixtures of a live test command.
 *
 * A command of the end-to-end base seeds its decor straight in the store —
 * faster than the API, and it can pose rows the API refuses to create — then
 * removes everything carrying its reserved prefix, at the start of the run and
 * again at the end.
 *
 * 🚨 **The prefix is an argument, never a constant of this trait.** Each command
 * owns its own : a command that seeds under `__test_apt_` does so
 * precisely so the other commands' sweeps leave its fixtures alone. A trait
 * carrying a `TEST_PREFIX` would be worse than inconvenient — PHP refuses the
 * composition outright when the host class declares the same constant with a
 * different value ("the definition differs and is considered incompatible"), so
 * three of the commands would stop loading.
 *
 * Consumes `oihana\arango\models\traits\ArangoTrait` (`getDocuments()`), so the
 * host command must also use that trait.
 *
 * @package oihana\api\commands\tests\traits
 * @author  Marc Alcaraz
 */
trait ArangoTestFixturesTrait
{
    /**
     * Seeds one throwaway document and answers its `_key`.
     *
     * A failure is swallowed **on purpose**, and the caller asserts on the
     * answer : a command re-run before its sweep ran meets a key that is already
     * taken, which is an expected outcome of the fixture dance and not a reason
     * to stop the run.
     *
     * @param string|null          $collection The collection to seed, or `null` when it was never configured.
     * @param array<string, mixed> $document   The document to pose.
     *
     * @return string|null The `_key` of the seeded document, or `null` when nothing landed.
     */
    protected function insertTestDocument( ?string $collection , array $document ) :?string
    {
        if( $collection === null )
        {
            return null ;
        }

        try
        {
            $keys = $this->getDocuments
            (
                'INSERT @doc INTO @@collection RETURN NEW._key' ,
                [ '@collection' => $collection , 'doc' => $document ] ,
                [] ,
                true
            ) ;
        }
        catch( Throwable )
        {
            return null ;
        }

        $key = $keys[ 0 ] ?? null ;

        return is_string( $key ) ? $key : null ;
    }

    /**
     * Seeds one throwaway document and answers whether it landed.
     *
     * The reading almost every caller wants : fixtures are posed as a chain —
     * `$seeded = $this->seedTestDocument( … ) && $this->seedTestDocument( … )` —
     * which stops at the first one that did not land, and the command asserts on
     * `$seeded`. Use {@see insertTestDocument()} when the `_key` of the row is
     * needed afterwards.
     *
     * 🚨 A chain on the `_key` itself would read the truth of a string, where
     * `'0'` is false in PHP. Hence a method that answers a boolean, rather than
     * a boolean read off a key.
     *
     * @param string|null          $collection The collection to seed, or `null` when it was never configured.
     * @param array<string, mixed> $document   The document to pose.
     */
    protected function seedTestDocument( ?string $collection , array $document ) :bool
    {
        return $this->insertTestDocument( $collection , $document ) !== null ;
    }

    /**
     * Removes every document of a collection whose `$field` opens with `$prefix`.
     *
     * 🚨 **An empty prefix removes nothing, and that guard is the whole safety of
     * this method.** `LEFT( d.id , 0 )` answers `''`, which equals the empty
     * prefix for *every* row : the sweep would empty the collection — real data
     * included — and report a clean run. The nine hand-written sweeps this
     * method replaces could not meet the case, because each had its prefix
     * frozen inside the query ; making the prefix an argument is what opens it.
     *
     * The prefix and its length are **bound**, never written into the query, so
     * a command that changes its prefix cannot leave a sweep matching the former
     * one. `$field`, which cannot be bound, is interpolated : it is an attribute
     * name written by the command — `id`, `name`, `_from` — never anything read
     * from outside.
     *
     * A failure rises. Use {@see sweepTestPrefixed()} to report it instead.
     *
     * @param string|null $collection The collection to sweep, or `null` when it was never configured.
     * @param string      $prefix     The reserved prefix. Nothing is removed when it is empty.
     * @param string      $field      The attribute carrying the prefix. Defaults to `id`.
     *
     * @throws Throwable When the query fails.
     */
    protected function removeTestPrefixed( ?string $collection , string $prefix , string $field = Prop::ID ) :void
    {
        if( $collection === null || $prefix === '' )
        {
            return ;
        }

        $this->getDocuments
        (
            sprintf( 'FOR d IN @@collection FILTER LEFT( d.%s , @length ) == @prefix REMOVE d IN @@collection' , $field ) ,
            [ '@collection' => $collection , 'length' => strlen( $prefix ) , 'prefix' => $prefix ] ,
            [] ,
            true
        ) ;
    }

    /**
     * The same sweep, reporting a failure instead of letting it rise.
     *
     * A sweep that cannot run is worth saying out loud — leftover fixtures make
     * the next assertions read strangely — but it is not worth losing the run
     * over, which is why most commands report and carry on.
     *
     * @return bool Whether the sweep ran.
     */
    protected function sweepTestPrefixed( SymfonyStyle $io , ?string $collection , string $prefix , string $field = Prop::ID ) :bool
    {
        try
        {
            $this->removeTestPrefixed( $collection , $prefix , $field ) ;
        }
        catch( Throwable $e )
        {
            $io->writeln( "  <comment>· sweep $collection skipped: " . $e->getMessage() . '</comment>' ) ;

            return false ;
        }

        return true ;
    }

    /**
     * Removes every edge of a collection whose source or target no longer exists,
     * reporting a failure instead of letting it rise.
     *
     * 🚨 **A fixture removed by a raw `REMOVE` leaves its edges behind.** The raw
     * removal bypasses the model, hence its `afterDelete` signal, hence the cascade
     * that would have taken the edges away. A dead edge is not harmless : the
     * database may hand the key of a removed document to the next one, and an edge
     * still leaving that key then speaks for the newcomer — or, under a unique
     * index on `_from`, refuses its creation outright.
     *
     * Sweeping on the dangling end rather than on a prefix also collects what
     * earlier runs left behind, and can never touch an edge whose both vertices
     * are alive.
     *
     * @param SymfonyStyle $io
     * @param string|null  $collection The edge collection, or `null` when it was never configured.
     *
     * @return bool Whether the sweep ran.
     */
    protected function sweepDanglingEdges( SymfonyStyle $io , ?string $collection ) :bool
    {
        if( $collection === null )
        {
            return true ;
        }

        try
        {
            $this->getDocuments
            (
                'FOR e IN @@collection FILTER DOCUMENT( e._from ) == null OR DOCUMENT( e._to ) == null REMOVE e IN @@collection' ,
                [ '@collection' => $collection ] ,
                [] ,
                true
            ) ;
        }
        catch( Throwable $e )
        {
            $io->writeln( "  <comment>· sweep $collection skipped: " . $e->getMessage() . '</comment>' ) ;

            return false ;
        }

        return true ;
    }
}
