<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;
use oihana\api\commands\tests\auth\traits\ApiClientTrait;
use oihana\api\commands\tests\auth\traits\ApiTestHousekeepingTrait;
use oihana\api\commands\tests\auth\traits\ApiTestLockTrait;

use oihana\arango\enums\Arango;
use oihana\api\commands\tests\traits\ArangoTestFixturesTrait;
use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\api\commands\tests\traits\ApiTestRateLimitTrait;
use oihana\api\controllers\auth\UsersController;
use oihana\api\enums\ApiReason;
use oihana\enums\http\HttpMethod;
use oihana\enums\Output;
use oihana\memcached\traits\MemcachedInitTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;
use org\schema\constants\Schema;
use xyz\oihana\schema\constants\Oihana;

/**
 * Integration test for the business-identity link surface
 * (`/users/{id}/identities` + `/me/identities`).
 *
 * Increment 1 — seller case (no `worksFor`) :
 * - attach   `POST /users/{id}/identities/{personKey}`
 * - duplicate `POST` → 409
 * - a second person of the same type → 409
 * - the person of another account → 409
 * - read     `GET /users/{id}/identities` (subject.id + additionalType, worksFor null)
 * - read     `GET /me/identities` (read-only shape)
 * - detach   `DELETE /users/{id}/identities/{personKey}`
 *
 * Increment 2 (later) — customer-contact case : a fake organization + a
 * `customer_has_employee` edge, asserting `subject.worksFor` resolves INBOUND.
 *
 * Uses throwaway fixtures (an ephemeral user via `sendInvitation=false`, a fake
 * `people` person inserted directly — people has no write route), all cleaned
 * up ; a start-of-run sweep removes any `__test_*` residue.
 *
 * Usage :
 * ```shell
 * bin/console.php command:auth:test:identities --token <access_token>
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestIdentitiesCommand extends Kernel
{
    /**
     * Creates a new AuthTestIdentitiesCommand instance.
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeApiClient( $init ) ;
        $this->initializeDatabase ( $init , $container ) ;
        $this->initializeMemcached( $init , $container ) ;

        $this->peopleModel               = is_string( $init[ self::PEOPLE_MODEL ]               ?? null ) ? $init[ self::PEOPLE_MODEL ]               : null ;
        $this->peopleCollection          = is_string( $init[ self::PEOPLE_COLLECTION ]          ?? null ) ? $init[ self::PEOPLE_COLLECTION ]          : null ;
        $this->userHasIdentityCollection = is_string( $init[ self::USER_HAS_IDENTITY_COLLECTION ] ?? null ) ? $init[ self::USER_HAS_IDENTITY_COLLECTION ] : null ;
        $this->organizationsCollection      = is_string( $init[ self::ORGANIZATIONS_COLLECTION ]      ?? null ) ? $init[ self::ORGANIZATIONS_COLLECTION ]      : null ;
        $this->customerHasEmployeeCollection = is_string( $init[ self::CUSTOMER_HAS_EMPLOYEE_COLLECTION ] ?? null ) ? $init[ self::CUSTOMER_HAS_EMPLOYEE_COLLECTION ] : null ;
    }

    use ApiAssertionsTrait       ,
        ApiClientTrait           ,
        ApiTestHousekeepingTrait ,
        ApiTestLockTrait         ,
        ApiTestRateLimitTrait    ,
        ArangoTestFixturesTrait  ,
        ArangoTrait              ,
        MemcachedInitTrait       ;

    /**
     * Initialization key for the people Documents model (insert / remove a
     * throwaway person to link as a business identity).
     */
    public const string PEOPLE_MODEL = 'peopleModel' ;

    /**
     * Initialization key for the `people` collection name (AQL sweep).
     */
    public const string PEOPLE_COLLECTION = 'peopleCollection' ;

    /**
     * Initialization key for the `user_has_identity` collection name (sweep + checks).
     */
    public const string USER_HAS_IDENTITY_COLLECTION = 'userHasIdentityCollection' ;

    /**
     * Initialization key for the `organizations` collection name (fake customer org).
     */
    public const string ORGANIZATIONS_COLLECTION = 'organizationsCollection' ;

    /**
     * Initialization key for the `customer_has_employee` collection name (the
     * INBOUND edge that resolves `worksFor`).
     */
    public const string CUSTOMER_HAS_EMPLOYEE_COLLECTION = 'customerHasEmployeeCollection' ;

    /**
     * The people Documents model id.
     */
    protected ?string $peopleModel = null ;

    /**
     * The `people` collection name.
     */
    protected ?string $peopleCollection = null ;

    /**
     * The `user_has_identity` collection name.
     */
    protected ?string $userHasIdentityCollection = null ;

    /**
     * The `organizations` collection name.
     */
    protected ?string $organizationsCollection = null ;

    /**
     * The `customer_has_employee` collection name.
     */
    protected ?string $customerHasEmployeeCollection = null ;

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->configureApiClientOptions() ;
    }

    /**
     * Executes the current command.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Business Identities Integration Test' ) ;

        if ( !$this->acquireFixturesLock( $input , $output ) )
        {
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        $client = $this->buildApiClient( $input , $io ) ;

        if( $client === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $this->resetRateLimitCounters( $io ) ;

        // Self-heal : remove any leftover `__test_*` artifact from a previous run.
        $io->section( 'Step 0 — Housekeeping (sweep leftover test artifacts)' ) ;
        $this->sweepTestUsers     ( $client , $io ) ;
        $this->sweepArangoTestData( $io ) ;
        $io->writeln( '  <info>✓</info> housekeeping done' ) ;

        $io->writeln( '' ) ;

        $cleanup   = [] ;
        $errors    = 0 ;
        $passed    = 0 ;
        $sellerKey = null ; // hoisted : fake person dropped in the cleanup section

        try
        {
            $suffix      = bin2hex( random_bytes( 4 ) ) ;
            $sellerType  = 'https://schema.oihana.xyz/TestSeller' ;
            $sellerId    = "__test_seller_$suffix" ;

            // ----- Step 1 — Create an ephemeral target user
            $io->section( 'Step 1 — Create an ephemeral user (POST /users, sendInvitation=false)' ) ;

            $userEmail = "__test_identities_$suffix@example.com" ;
            [ $createdUser , $userStatus , $userRaw ] = $this->apiPostVerbose( $client , '/users' ,
            [
                Schema::GIVEN_NAME => 'Test' , Schema::FAMILY_NAME => "Identities$suffix" ,
                Schema::EMAIL      => $userEmail , UsersController::SEND_INVITATION_KEY => false ,
            ]) ;
            $userKey = is_array( $createdUser ) ? ( $createdUser[ Schema::_KEY ] ?? null ) : null ;

            if( !$userKey )
            {
                $userKey = $this->resolveUserKeyByEmail( $client , $userEmail ) ;
            }

            [ $passed , $errors ] = $this->check( $io , $userStatus >= 200 && $userStatus < 300 && $userKey !== null , "POST /users (status=$userStatus, _key=$userKey)" , $passed , $errors ) ;

            if( !$userKey )
            {
                $io->writeln( '  <comment>  response body:</comment> ' . substr( $userRaw , 0 , 400 ) ) ;
                $io->error( 'Cannot continue — user creation failed' ) ;

                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $cleanup[] = [ HttpMethod::DELETE , "/users/$userKey" ] ;

            // ----- Step 2 — Insert a fake seller person (no worksFor)
            $io->section( 'Step 2 — Insert a fake seller person' ) ;

            if( $this->peopleModel !== null )
            {
                try
                {
                    $inserted = $this->container->get( $this->peopleModel )->insert
                    ([
                        Arango::DOC =>
                        [
                            Schema::ID              => $sellerId ,
                            Schema::GIVEN_NAME      => 'Test' ,
                            Schema::FAMILY_NAME     => "Seller$suffix" ,
                            Schema::ADDITIONAL_TYPE => $sellerType ,
                        ] ,
                    ]) ;

                    $sellerKey = is_object( $inserted ) ? ( $inserted->_key ?? null ) : null ;
                }
                catch( Throwable $e )
                {
                    $io->writeln( '  <comment>  insert error:</comment> ' . $e->getMessage() ) ;
                }
            }

            [ $passed , $errors ] = $this->check( $io , $sellerKey !== null , "fake seller person inserted (_key=$sellerKey)" , $passed , $errors ) ;

            if( $sellerKey === null )
            {
                $io->error( 'Cannot continue — fake person insertion failed' ) ;
            }
            else
            {
                // ----- Step 3 — Attach the identity
                $io->section( 'Step 3 — Attach identity (POST /users/{id}/identities/{personKey})' ) ;

                $attachStatus = $this->apiPostStatus( $client , "/users/$userKey/identities/$sellerKey" , [] ) ;
                [ $passed , $errors ] = $this->check( $io , $attachStatus >= 200 && $attachStatus < 300 , "POST attach (status=$attachStatus)" , $passed , $errors ) ;

                // ----- Step 4 — Duplicate attach → 409
                $io->section( 'Step 4 — Duplicate attach → 409' ) ;

                [ , $dupStatus , $dupRaw ] = $this->apiPostVerbose( $client , "/users/$userKey/identities/$sellerKey" , [] ) ;
                [ $passed , $errors ] = $this->checkRefusal( $io , $dupStatus , $dupRaw , ApiReason::IDENTITY_ALREADY_ATTACHED , 'duplicate attach' , $passed , $errors ) ;

                // ----- Step 5 — A second person of the same type → 409
                $io->section( 'Step 5 — Second person of the same type → 409' ) ;

                $secondKey = $this->insertTestDocument( $this->peopleCollection , [ Schema::ID => "__test_seller_2_$suffix" , Schema::GIVEN_NAME => 'Test' , Schema::FAMILY_NAME => "Second$suffix" , Schema::ADDITIONAL_TYPE => $sellerType ] ) ;

                [ $passed , $errors ] = $this->check( $io , $secondKey !== null , "second fake seller person inserted (_key=$secondKey)" , $passed , $errors ) ;

                if( $secondKey !== null )
                {
                    [ , $typeStatus , $typeRaw ] = $this->apiPostVerbose( $client , "/users/$userKey/identities/$secondKey" , [] ) ;
                    [ $passed , $errors ] = $this->checkRefusal( $io , $typeStatus , $typeRaw , ApiReason::IDENTITY_TYPE_ALREADY_HELD , 'second identity of the type' , $passed , $errors ) ;
                }

                // ----- Step 6 — The person of another account → 409
                // The other account is the edge alone : no vertex is needed, and
                // the sweep removes it with the other dangling edges.
                $io->section( 'Step 6 — Person of another account → 409' ) ;

                $takenKey = $this->insertTestDocument( $this->peopleCollection , [ Schema::ID => "__test_taken_$suffix" , Schema::GIVEN_NAME => 'Test' , Schema::FAMILY_NAME => "Taken$suffix" , Schema::ADDITIONAL_TYPE => 'https://schema.oihana.xyz/TestTaken' ] ) ;
                $takenOk  = $takenKey !== null && $this->insertEdge( $this->userHasIdentityCollection , "users/__test_other_$suffix" , "people/$takenKey" ) ;

                [ $passed , $errors ] = $this->check( $io , $takenOk , "fake person linked to another account (_key=$takenKey)" , $passed , $errors ) ;

                if( $takenOk )
                {
                    [ , $takenStatus , $takenRaw ] = $this->apiPostVerbose( $client , "/users/$userKey/identities/$takenKey" , [] ) ;
                    [ $passed , $errors ] = $this->checkRefusal( $io , $takenStatus , $takenRaw , ApiReason::IDENTITY_ALREADY_TAKEN , 'person of another account' , $passed , $errors ) ;
                }

                // ----- Step 7 — Read the user's identities
                $io->section( 'Step 7 — Read identities (GET /users/{id}/identities)' ) ;

                $identities = $this->apiGet( $client , "/users/$userKey/identities" ) ;
                $identities = is_array( $identities ) ? $identities : [] ;

                $first   = $identities[ 0 ] ?? null ;
                $subject = is_array( $first ) ? ( $first[ Oihana::SUBJECT ] ?? null ) : null ;
                $subject = is_array( $subject ) ? $subject : [] ;

                [ $passed , $errors ] = $this->check( $io , count( $identities ) === 1 , 'one identity attached, the refused ones left nothing' , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , ( $subject[ Schema::ID ]              ?? null ) === $sellerId   , "subject.id == $sellerId" , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , ( $subject[ Schema::ADDITIONAL_TYPE ] ?? null ) === $sellerType , 'subject.additionalType matches' , $passed , $errors ) ;
                // The seller pivot reads subject._key — assert the projection exposes it.
                [ $passed , $errors ] = $this->check( $io , !empty( $subject[ Schema::_KEY ] ?? null ) , 'subject._key present (seller pivot key)' , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , empty( $subject[ Schema::WORKS_FOR ] ?? null ) , 'subject.worksFor is empty for a seller (no inbound edge)' , $passed , $errors ) ;

                // ----- Step 8 — Read the caller's own identities (shape only)
                // The caller (the token owner) usually has no business identity,
                // so the body is null/empty rather than a populated list — both
                // are a valid "endpoint responds, no error" shape. The populated
                // shape is already asserted on /users/{id}/identities (Step 7).
                $io->section( 'Step 8 — Read own identities (GET /me/identities)' ) ;

                [ $meIdentities , $meStatus ] = $this->apiGetVerbose( $client , '/me/identities' ) ;
                [ $passed , $errors ] = $this->check( $io , $meStatus === 200 && ( $meIdentities === null || is_array( $meIdentities ) ) , "GET /me/identities returns 200 (array or empty, status=$meStatus)" , $passed , $errors ) ;

                // ----- Step 9 — Detach the identity
                $io->section( 'Step 9 — Detach identity (DELETE /users/{id}/identities/{personKey})' ) ;

                $detachStatus = $this->apiDeleteStatus( $client , "/users/$userKey/identities/$sellerKey" ) ;
                [ $passed , $errors ] = $this->check( $io , $detachStatus >= 200 && $detachStatus < 300 , "DELETE detach (status=$detachStatus)" , $passed , $errors ) ;

                $after = $this->apiGet( $client , "/users/$userKey/identities" ) ;
                $after = is_array( $after ) ? $after : [] ;
                [ $passed , $errors ] = $this->check( $io , count( $after ) === 0 , 'identity removed after detach' , $passed , $errors ) ;
            }

            // =====================================================
            // Customer-contact case — worksFor resolved INBOUND
            // =====================================================

            $contactType = 'https://schema.oihana.xyz/TestContact' ;
            $orgType     = 'https://schema.oihana.xyz/TestCustomer' ;
            $contactId   = "__test_contact_$suffix" ;
            $orgId       = "__test_org_$suffix" ;

            // ----- Step 10 — Fake org + fake contact + customer_has_employee edge
            $io->section( 'Step 10 — Insert a fake customer org + contact + customer_has_employee edge' ) ;

            $orgKey     = $this->insertTestDocument( $this->organizationsCollection , [ Schema::ID => $orgId , Schema::NAME => "Test Org $suffix" , Schema::ADDITIONAL_TYPE => $orgType ] ) ;
            $contactKey = null ;

            if( $this->peopleModel !== null )
            {
                try
                {
                    $inserted = $this->container->get( $this->peopleModel )->insert
                    ([
                        Arango::DOC => [ Schema::ID => $contactId , Schema::GIVEN_NAME => 'Test' , Schema::FAMILY_NAME => "Contact$suffix" , Schema::ADDITIONAL_TYPE => $contactType ] ,
                    ]) ;
                    $contactKey = is_object( $inserted ) ? ( $inserted->_key ?? null ) : null ;
                }
                catch( Throwable $e )
                {
                    $io->writeln( '  <comment>  contact insert error:</comment> ' . $e->getMessage() ) ;
                }
            }

            // Edge direction : customer_has_employee { _from: org , _to: person } —
            // worksFor is resolved by traversing it INBOUND from the person.
            $edgeOk = ( $orgKey && $contactKey )
                && $this->insertEdge( $this->customerHasEmployeeCollection , "organizations/$orgKey" , "people/$contactKey" ) ;

            [ $passed , $errors ] = $this->check( $io , $orgKey && $contactKey && $edgeOk , "fake org ($orgKey) + contact ($contactKey) + edge inserted" , $passed , $errors ) ;

            if( $userKey && $contactKey && $edgeOk )
            {
                // ----- Step 11 — Attach the customer-contact identity
                $io->section( 'Step 11 — Attach the customer-contact identity' ) ;

                $attach2 = $this->apiPostStatus( $client , "/users/$userKey/identities/$contactKey" , [] ) ;
                [ $passed , $errors ] = $this->check( $io , $attach2 >= 200 && $attach2 < 300 , "POST attach contact (status=$attach2)" , $passed , $errors ) ;

                // ----- Step 12 — worksFor resolves INBOUND to the org
                $io->section( 'Step 12 — worksFor resolved INBOUND (GET /users/{id}/identities)' ) ;

                $ids2     = $this->apiGet( $client , "/users/$userKey/identities" ) ;
                $ids2     = is_array( $ids2 ) ? $ids2 : [] ;
                $worksFor = null ;
                $found    = false ;

                foreach( $ids2 as $entry )
                {
                    $subj = is_array( $entry ) ? ( $entry[ Oihana::SUBJECT ] ?? null ) : null ;

                    if( is_array( $subj ) && ( $subj[ Schema::ID ] ?? null ) === $contactId )
                    {
                        $found    = true ;
                        $worksFor = is_array( $subj[ Schema::WORKS_FOR ] ?? null ) ? $subj[ Schema::WORKS_FOR ] : [] ;
                        break ;
                    }
                }

                [ $passed , $errors ] = $this->check( $io , $found , "contact identity present (subject.id == $contactId)" , $passed , $errors ) ;
                [ $passed , $errors ] = $this->check( $io , ( $worksFor[ Schema::ID ] ?? null ) === $orgId , "subject.worksFor resolved INBOUND (worksFor.id == $orgId)" , $passed , $errors ) ;
                // The customer pivot reads worksFor._key — assert the projection exposes it.
                [ $passed , $errors ] = $this->check( $io , !empty( $worksFor[ Schema::_KEY ] ?? null ) , 'subject.worksFor._key present (customer pivot key)' , $passed , $errors ) ;

                // ----- Step 13 — Detach the customer-contact identity
                $io->section( 'Step 13 — Detach the customer-contact identity' ) ;

                $detach2 = $this->apiDeleteStatus( $client , "/users/$userKey/identities/$contactKey" ) ;
                [ $passed , $errors ] = $this->check( $io , $detach2 >= 200 && $detach2 < 300 , "DELETE detach contact (status=$detach2)" , $passed , $errors ) ;
            }
        }
        catch( Throwable $e )
        {
            $io->error( 'Unexpected error : ' . $e->getMessage() ) ;
            $errors++ ;
        }

        // ----- Cleanup
        $io->section( 'Cleanup' ) ;

        // The ephemeral user goes through the API (cascades Zitadel + Casbin +
        // its user_has_identity edges).
        foreach( array_reverse( $cleanup ) as [ $method , $path ] )
        {
            try
            {
                $response = $client->request( $method , $path ) ;
                $status   = $response->getStatusCode() ;
                $icon     = $status < 300 ? '<info>✓</info>' : '<comment>·</comment>' ;
                $io->writeln( "  $icon $method $path → $status" ) ;
            }
            catch( Throwable $e )
            {
                $io->writeln( "  <comment>·</comment> $method $path → " . $e->getMessage() ) ;
            }
        }

        // The Arango-only fixtures (fake people / orgs + now-dangling edges) have
        // no HTTP write route — the prefix sweep is the catch-all teardown.
        $this->sweepArangoTestData( $io ) ;
        $io->writeln( '  <info>✓</info> Arango fixtures swept' ) ;

        // ----- Summary
        $io->writeln( '' ) ;

        if( $errors === 0 )
        {
            $io->success( "All $passed tests passed!" ) ;
        }
        else
        {
            $io->warning( "$passed passed, $errors failed" ) ;
        }

        return $this->endCommand( $input , $output , $errors === 0 ? ExitCode::SUCCESS : ExitCode::FAILURE , $timestamp ) ;
    }

    // =========================================================================
    // Private — Arango fixtures & sweep
    // =========================================================================


    /**
     * Checks that a link is refused by a `409` that tells the expected reason.
     *
     * @param SymfonyStyle $io     The console style.
     * @param int          $status The status answered.
     * @param string       $raw    The body answered.
     * @param string       $reason The reason expected.
     * @param string       $label  What is refused.
     * @param int          $passed The checks passed so far.
     * @param int          $errors The checks failed so far.
     *
     * @return array{0: int, 1: int} The checks passed and failed.
     */
    private function checkRefusal( SymfonyStyle $io , int $status , string $raw , string $reason , string $label , int $passed , int $errors ) :array
    {
        $body  = json_decode( $raw , true ) ;
        $found = is_array( $body ) ? ( $body[ Output::REASON ] ?? null ) : null ;

        return $this->check( $io , $status === 409 && $found === $reason , "$label → 409 $reason (got $status " . ( is_string( $found ) ? $found : 'no reason' ) . ')' , $passed , $errors ) ;
    }

    /**
     * Inserts an edge `{ _from , _to }` into an edge collection via AQL.
     *
     * @return bool `true` on success.
     */
    private function insertEdge( ?string $collection , string $from , string $to ) : bool
    {
        if( $collection === null )
        {
            return false ;
        }

        try
        {
            $this->getDocuments
            (
                'INSERT { _from: @from , _to: @to } INTO @@collection' ,
                [ '@collection' => $collection , 'from' => $from , 'to' => $to ] ,
                [] ,
                true
            ) ;

            return true ;
        }
        catch( Throwable )
        {
            return false ;
        }
    }

    /**
     * Sweeps the Arango-only test residue with no HTTP write route : fake people
     * + organizations (`id` starting with `__test_`) and the now-dangling
     * `user_has_identity` / `customer_has_employee` edges (source or target gone).
     */
    private function sweepArangoTestData( SymfonyStyle $io ) : void
    {
        $this->sweepTestPrefixed( $io , $this->peopleCollection , self::TEST_PREFIX ) ;
        $this->sweepTestPrefixed( $io , $this->organizationsCollection , self::TEST_PREFIX ) ;
        $this->sweepDanglingEdges( $io , $this->userHasIdentityCollection ) ;
        $this->sweepDanglingEdges( $io , $this->customerHasEmployeeCollection ) ;
    }

}
