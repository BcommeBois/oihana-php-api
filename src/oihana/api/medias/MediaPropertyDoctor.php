<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\ContainerInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\CountModel ;

use org\schema\constants\Schema ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\notIn ;
use function oihana\core\strings\key ;

/**
 * The diagnosis of the properties of media : those that are missing, those that no longer hold, the links to a property that
 * is gone, the resources without a media their property needs, and what each property holds.
 *
 * - {@see alerts()} says what must be looked at ; {@see MediaDoctor} tells it with the rest of the media library ;
 * - {@see measures()} counts the media of each property, and those it no longer takes — a rule made stricter refuses media
 *   on purpose : it is a number, never an alert.
 *
 * ```php
 * $doctor = new MediaPropertyDoctor( $properties , $resources , $attacher , $review , InstanceProperties::DEFAULTS , $container ) ;
 *
 * $doctor->alerts() ; // [ 'The property of media "shops.logo" is missing : ...' ]
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaPropertyDoctor
{
    /**
     * Creates the diagnosis.
     *
     * @param MediaProperties            $properties The properties.
     * @param MediaResources             $resources  The register of the types of resource : a property a type shows is missed when
     *                                               it is not there.
     * @param MediaAttacher              $attacher   The links between the media and the resources.
     * @param MediaPropertyReview|null   $review     The review, which counts the media ; null counts none.
     * @param list<array<string, mixed>> $expected   The properties of the instance, those the `init` of the command makes : one is
     *                                               missed when it is not there.
     * @param ContainerInterface|null    $container  The container that holds the models the types of resource name : with the
     *                                               review, they tell the resources without a media their property needs ; null
     *                                               does not tell them.
     */
    public function __construct
    (
        private MediaProperties      $properties ,
        private MediaResources       $resources  ,
        private MediaAttacher        $attacher   ,
        private ?MediaPropertyReview $review    = null ,
        private array                $expected  = [] ,
        private ?ContainerInterface  $container = null
    )
    {
    }

    /**
     * The bind variable of the resources that hold a media.
     */
    public const string BIND_HOLDERS = 'mediaPropertyDoctorHolders' ;

    /**
     * Returns what goes wrong with the properties, one sentence each. Empty when all is well.
     *
     * - a property of the instance, or one a type of resource shows, that is not there ;
     * - a property that cannot be read, or that no longer holds ({@see MediaProperties::issues()}) : its catalogues take no file
     *   any longer, its type is gone or shows it with another shape ;
     * - resources without the media their property needs ({@see MediaProperty::$required}) : nothing takes the last one out, but
     *   nothing puts the first one in either. A property turned off is not asked : it takes no media ;
     * - links to a property that is no longer there : their media are shown nowhere.
     *
     * @return list<string>
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException    When a property of the instance cannot be read.
     * @throws NotFoundExceptionInterface
     */
    public function alerts() :array
    {
        $documents = $this->documents() ;
        $alerts    = [] ;

        foreach ( $this->missing( $documents ) as $key => $expected )
        {
            $alerts[] = sprintf
            (
                $expected
                    ? 'The property of media "%s" is missing : run init of the properties.'
                    : 'The property of media "%s" is missing : its type of resource shows it, make it.' ,
                $key
            ) ;
        }

        foreach ( $documents as $key => $document )
        {
            try
            {
                $property = MediaProperty::fromArray( $document ) ;
            }
            catch ( InvalidArgumentException $exception )
            {
                $alerts[] = sprintf( 'The property of media "%s" cannot be read : %s' , $key , $exception->getMessage() ) ;
                continue ;
            }

            $issues = $this->properties->issues( $document ) ;

            if ( $issues !== [] )
            {
                $alerts[] = sprintf( 'The property of media "%s" : %s.' , $key , implode( ', ' , $issues ) ) ;
            }

            $empty = $this->withoutMedia( $property ) ;

            if ( $empty > 0 )
            {
                $alerts[] = sprintf( 'The property of media "%s" needs its media : %d resource(s) without one, choose it.' , $key , $empty ) ;
            }
        }

        foreach ( array_diff_key( $this->attacher->counts() , $documents ) as $key => $count )
        {
            $alerts[] = sprintf( '%d link(s) to the property of media "%s", which is no longer there : destroy removes them.' , $count , $key ) ;
        }

        return $alerts ;
    }

    /**
     * Counts what each property holds ({@see MediaPropertyReview::measure()}). A property that cannot be read is left aside.
     *
     * @return array<string, array{mediaCount: int, trashCount: int, unadmittedCount: int, unadmittedReasons: array<string, int>}>|null
     *         By key of property ; null without the review.
     *
     * @throws BindException
     */
    public function measures() :?array
    {
        if ( $this->review === null )
        {
            return null ;
        }

        $properties = [] ;

        foreach ( $this->documents() as $document )
        {
            try
            {
                $properties[] = MediaProperty::fromArray( $document ) ;
            }
            catch ( InvalidArgumentException )
            {
                continue ;
            }
        }

        return $this->review->measure( $properties ) ;
    }

    /**
     * Returns the documents of the properties, by key.
     *
     * @return array<string, array<string, mixed>>
     */
    private function documents() :array
    {
        $documents = [] ;

        foreach ( $this->properties->all() as $document )
        {
            $key = $document[ Schema::_KEY ] ?? null ;

            if ( is_string( $key ) )
            {
                $documents[ $key ] = $document ;
            }
        }

        return $documents ;
    }

    /**
     * Returns the properties that are not there, by key : those of the instance, and those a type of resource shows.
     *
     * @param array<string, array<string, mixed>> $documents The documents of the properties, by key.
     *
     * @return array<string, bool> Whether the instance declares it — `init` makes it —, by key.
     *
     * @throws InvalidArgumentException When a property of the instance cannot be read.
     */
    private function missing( array $documents ) :array
    {
        $missing = [] ;

        foreach ( $this->resources->values() as $resource )
        {
            foreach ( array_keys( $resource->fields ?? [] ) as $name )
            {
                $missing[ $resource->key . MediaProperty::SEPARATOR . $name ] = false ;
            }
        }

        foreach ( $this->expected as $property )
        {
            $missing[ MediaProperty::fromArray( $property )->key() ] = true ;
        }

        $missing = array_diff_key( $missing , $documents ) ;

        ksort( $missing ) ;

        return $missing ;
    }

    /**
     * Counts the resources that show no media in a property that needs one.
     *
     * @param MediaProperty $property The property.
     *
     * @return int 0 for a property that needs none or is turned off, and when nothing can tell : without the review or the
     *             container, or when no model counts the resources of its type.
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function withoutMedia( MediaProperty $property ) :int
    {
        if ( !$property->required || !$property->active || $this->review === null )
        {
            return 0 ;
        }

        $service = $this->resources->get( $property->resource )?->model ;
        $model   = $service !== null && $this->container?->has( $service ) === true ? $this->container->get( $service ) : null ;

        if ( !$model instanceof CountModel )
        {
            return 0 ;
        }

        $binds = [] ;

        return $model->count
        ([
            Arango::CONDITIONS => [ notIn( key( Schema::_ID , AQL::DOC ) , aqlBind( $this->review->holders( $property ) , $binds , self::BIND_HOLDERS ) ) ] ,
            Arango::BINDS      => $binds ,
        ]) ;
    }
}
