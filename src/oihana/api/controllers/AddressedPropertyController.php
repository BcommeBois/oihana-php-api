<?php

namespace oihana\api\controllers;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;

use oihana\api\medias\controllers\traits\MediaHeldTrait;
use oihana\api\medias\enums\MediaRelation;
use oihana\arango\controllers\PropertyController;
use oihana\exceptions\http\Error404;

/**
 * Serves one property of a document as a sub-resource, and refuses an address
 * naming no document.
 *
 * ### The rule, and why it is not the library's
 *
 * {@see PropertyController} answers `200` with a null result for the three cases
 * a property read can hit, and says so in its own code : an unknown identifier, a
 * document the scope filtered out, and a visible document whose property is
 * simply absent. Telling the first two apart from the third would tell a caller
 * **which** it hit — and where a scope hides documents, that is exactly what must
 * not be said. On the five product sub-resources, a null meaning « it exists, and
 * is hidden from you » would map out what ADR-0012 hides.
 *
 * So the rule is not « always refuse », it is :
 *
 * > **an empty answer is justified only where not distinguishing protects
 * > something.** Where the caller may already know the document exists, the
 * > uniform null hides nothing from them but their own typing mistake.
 *
 * This controller is for the second case : the administration sub-resources,
 * reached by accounts that may already list the parent. The generic one stays in
 * place everywhere else.
 *
 * ### What the refusal reads, and what it costs
 *
 * Nothing more : the document read by the property query **is** the existence
 * answer. A parent that exists without that property comes back as a document
 * whose property is absent ; an unknown identifier comes back as no document at
 * all. So the hook refuses on the second and stays silent on the first, without a
 * second query. It tests for an **object** rather than for `null` : a found
 * document is always one, a missed read is whatever the model's miss value
 * happens to be.
 *
 * 🚨 **It is sound only while the surface carries no scope.** The day one is
 * added, « no document » stops meaning « no parent » and starts meaning « none you
 * may see » — and the refusal has to move to an explicit existence probe, or go.
 *
 * ⚠️ On a `PATCH`, the hook also sees the written document and its reload. The
 * write path already answers `404` of its own when the update matches nothing, so
 * the only visible difference is which of the two messages comes back ; a reload
 * answering nothing after a successful write cannot happen on an unscoped surface.
 *
 * @package oihana\api\controllers
 * @author  Marc Alcaraz
 */
class AddressedPropertyController extends PropertyController
{
    /**
     * Creates a new AddressedPropertyController instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init      Supports the parent `PropertyController` keys plus {@see MediaRelation::HELD} and
     *                                        {@see MediaRelation::HELD_READER}: the media of the records held (optional),
     *                                        their paths told from the document.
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
    }

    use MediaHeldTrait ;

    /**
     * Refuses the request when no document answers the address, and gives the records the document holds their media.
     *
     * @param Request|null $request
     * @param array<array-key, mixed> $init
     * @param mixed $result The document the property query read, or nothing.
     *
     * @return void
     *
     * @throws Error404 When the route names a document that does not exist.
     */
    protected function afterModelCall( ?Request $request , array &$init , mixed &$result ) : void
    {
        parent::afterModelCall( $request , $init , $result ) ;

        if ( !is_object( $result ) )
        {
            throw new Error404( 'Not found' ) ;
        }

        $this->showMediaHeld( $request , $result ) ;
    }
}
