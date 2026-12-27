<?php

namespace oihana\api\medias\controllers ;

use ReflectionException ;

use Casbin\Exceptions\CasbinException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\controllers\traits\MediaHeldTrait ;
use oihana\api\medias\controllers\traits\MediaPropertyWriteTrait ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\controllers\DocumentsController ;
use oihana\exceptions\BindException ;
use oihana\exceptions\ValidationException ;
use oihana\exceptions\http\HttpException ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * Serves the documents of a collection with their media : an icon, a logo. Each is shown in the record, and chosen in the
 * request that changes the document, by its key ({@see MediaPropertyWriteTrait}).
 *
 * ```php
 * new MediaDocumentsController( $container ,
 * [
 *     Arango::MODEL   => Models::SHOPS ,
 *     Arango::PAYLOAD => [ HttpMethod::ALL => [ Schema::NAME => AQLType::STRING , Schema::LOGO => MediaFieldType::MEDIA ] ] ,
 *
 *     MediaRelation::ATTACHER   => MediaAttacher::class  ,
 *     MediaRelation::CATALOGUES => Catalogues::class     ,
 *     MediaRelation::FIELDS     => [ Schema::LOGO ]      ,
 *     MediaRelation::OBJECT     => '/medias'             ,
 *     MediaRelation::RELEASER   => MediaReleaser::class  ,
 *     MediaRelation::RESOURCE   => 'shops'               ,
 *     MediaRelation::RESOURCES  => MediaResources::class ,
 * ]) ;
 * ```
 *
 * Without {@see MediaRelation::RESOURCE}, it is the generic {@see DocumentsController} : a controller with rules of its own
 * extends it, and its definition says whether its documents have media. {@see MediaRelation::HELD} works with or without it :
 * the media of the records a document holds ({@see MediaHeldTrait}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers
 */
class MediaDocumentsController extends DocumentsController
{
    /**
     * Creates a new MediaDocumentsController instance.
     *
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      The keys of {@see DocumentsController} and, for documents with media, those of
     *                                        {@see MediaRelation}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeMediaHeld( $container , $init ) ;

        if ( isset( $init[ MediaRelation::RESOURCE ] ) )
        {
            $this->initializeMediaWrites( $container , $init ) ;
        }
    }

    use MediaHeldTrait          ,
        MediaPropertyWriteTrait ;

    /**
     * Links the media the request names, then gives those of the result their copies.
     *
     * @param Request|null $request The request.
     * @param array<mixed> $init    The options given to the model (by reference).
     * @param mixed        $result  What the model returned (by reference).
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws HttpException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function afterModelCall( ?Request $request , array &$init , mixed &$result ) :void
    {
        parent::afterModelCall( $request , $init , $result ) ;

        if ( $this->mediaResource !== null )
        {
            $this->writeMediaProperties( $request , $init , $result ) ;
            $this->presentMediaRelations( $result ) ;
        }

        $this->showMediaHeld( $request , $result ) ;
    }

    /**
     * Tells the model which catalogues the caller reads : a media of another one is not shown.
     *
     * @param Request|null         $request The request.
     * @param array<string, mixed> $init    The options given to the model (by reference).
     *
     * @return void
     *
     * @throws CasbinException
     */
    protected function beforeModelCall( ?Request $request , array &$init ) :void
    {
        parent::beforeModelCall( $request , $init ) ;

        if ( $this->mediaResource !== null )
        {
            $this->bindMediaRelations( $request , $init ) ;
        }
    }
}
