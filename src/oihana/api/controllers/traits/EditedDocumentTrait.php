<?php

namespace oihana\api\controllers\traits;

use Throwable;

use oihana\arango\enums\Arango;

use oihana\exceptions\http\Error400;

use function oihana\core\accessors\getKeyValue;
use function oihana\core\objects\toAssociativeArray;

/**
 * The groundwork an edit stands on : reading the document being written, and
 * replacing one of its frozen slots.
 *
 * An edit is not a creation. At creation everything is derived at once from what
 * the body designates ; on an edit the document already exists and the request
 * only names what moves. So an edit has to answer a question the creation never
 * asks — **what does the document hold today** — hence the targeted read below,
 * done once and kept.
 *
 * 🚨 **A frozen slot is replaced whole, never merged.** An update merges
 * sub-objects, so a field the new value does not carry would keep the one of the
 * record it replaces — a document pointed at a site whose e-mail belongs to
 * another, and worse, whose `_key` still names it. What the new value does not
 * say is therefore **named and emptied**, which is what {@see self::replacing()}
 * does.
 *
 * 🔑 **An edit that names several documents is refused.** A slot holds one value
 * per document ; a batch would silently take the first one's value for everyone.
 *
 * **Expects from its host** : `$this->model`, the documents model the targeted
 * read goes through.
 *
 * @package oihana\api\controllers\traits
 * @author  Marc Alcaraz
 */
trait EditedDocumentTrait
{
    /**
     * The documents the current request targets, read once each and keyed by
     * `_key` — so a guard costs one read per document, not one per lifecycle
     * hook.
     *
     * @var array<string,object|null>
     */
    protected array $targeted = [] ;

    /**
     * The single document an edit targets, read back from the base.
     *
     * A slot holds one value per document, so an edit that would point several
     * documents at one and the same value is refused rather than guessed.
     *
     * @param array<string,mixed> $init    The init about to be passed to the model.
     * @param string              $message The refusal shown when the edit targets several documents.
     *
     * @return object|null The document, or null when it cannot be read.
     *
     * @throws Error400 When the edit targets several documents at once.
     * @throws Throwable
     */
    protected function editedDocument( array $init , string $message ) :?object
    {
        $targets = $init[ Arango::VALUE ] ?? null ;
        $targets = is_array( $targets ) ? $targets : [ $targets ] ;

        if ( count( $targets ) !== 1 || !is_string( $targets[ 0 ] ?? null ) )
        {
            throw new Error400( $message ) ;
        }

        return $this->targetedDocument( $targets[ 0 ] ) ;
    }

    /**
     * Reads back one slot of the document an edit targets, as the document still
     * holds it — what the new value has to supersede.
     *
     * @param array<string,mixed> $init    The init about to be passed to the model.
     * @param string              $field   The slot to read.
     * @param string              $message The refusal shown when the edit targets several documents.
     *
     * @return mixed The slot as it stands, or null.
     *
     * @throws Error400 When the edit targets several documents at once.
     * @throws Throwable
     */
    protected function editedSlot( array $init , string $field , string $message ) :mixed
    {
        $document = $this->editedDocument( $init , $message ) ;

        return is_object( $document ) ? getKeyValue( $document , $field ) : null ;
    }

    /**
     * Turns a frozen copy into a **replacement** of the one it supersedes.
     *
     * 🚨 An update **merges** sub-objects rather than replacing them : a slot
     * written over another keeps every attribute the new value stays silent about.
     * Moving a document from one site to another therefore left the previous site's
     * telephone, e-mail or fax hanging under the new address — and, worse, its
     * `_key`, from which the model dutifully rebuilt a link to a record the new
     * value had nothing to do with.
     *
     * What the new value does not say is therefore **named and emptied**, at every
     * depth : a contact point survives the same way a postal field does. Lists are
     * left alone — a database replaces an array wholesale, it only merges objects.
     *
     * 🚨 **A sub-object of the copy may be an OBJECT, and it used to stop the
     * descent one level down.** A frozen copy is built from a record read back
     * through its model, where an address or a pair of coordinates comes back
     * HYDRATED — a `PostalAddress`, a `GeoCoordinates` — so the copy carried an
     * object where the descent only knew how to read an associative array.
     * Nothing below the first level was emptied, and a meeting moved onto another
     * place kept the telephone of the place it left hanging under the new
     * address. Measured.
     *
     * ⚠️ Converted with {@see toAssociativeArray()} in strict mode, never with a
     * bare `(array)` cast : casting a schema object hands back the MANGLED keys
     * of its protected members (`"\0*\0atType"`), which would travel straight
     * into the write. Measured too.
     *
     * @param array<array-key,mixed> $new The frozen copy about to be written.
     * @param mixed                  $old The value it supersedes, as the document still holds it.
     *
     * @return array<array-key,mixed> The copy, with an explicit null for everything it drops.
     */
    protected function replacing( array $new , mixed $old ) :array
    {
        $old = is_object( $old ) ? toAssociativeArray( $old , strict : true ) : $old ;

        if ( !is_array( $old ) )
        {
            return $new ;
        }

        foreach ( $old as $field => $value )
        {
            if ( !array_key_exists( $field , $new ) )
            {
                $new[ $field ] = null ;
                continue ;
            }

            // One level down, the same merge applies — and only to objects.
            $stored = $this->merging( $value ) ;
            $copy   = $stored === null ? null : $this->merging( $new[ $field ] ) ;

            if ( $copy !== null )
            {
                $new[ $field ] = $this->replacing( $copy , $stored ) ;
            }
        }

        return $new ;
    }

    /**
     * A document the request targets, read **once** however many times a guard is
     * asked about it.
     *
     * An edit runs the lifecycle hooks several times — around the existence probe,
     * around the write, then around the re-read the library answers with — so a
     * guard is asked as many times about the same document. The extra reads are
     * pure cost, and the last one is worse than that : it happens **after** the
     * write, and would therefore judge the state the request just produced, where
     * a guard asks what was true when the request arrived.
     *
     * Remembering the first read answers both at once.
     *
     * Reads only, and every one of them happens before the write : nothing in a
     * request can make a remembered copy stale.
     *
     * @param string $key The document `_key` the request targets.
     *
     * @return object|null The document, or null when it does not exist.
     *
     * @throws Throwable
     */
    protected function targetedDocument( string $key ) : ?object
    {
        if ( !array_key_exists( $key , $this->targeted ) )
        {
            $document = $this->model->get([ Arango::VALUE => $key ]) ;

            $this->targeted[ $key ] = is_object( $document ) ? $document : null ;
        }

        return $this->targeted[ $key ] ;
    }

    /**
     * The value as a **merging** one — an associative array — or null when it is
     * not one.
     *
     * The single place the two shapes a sub-object travels in are folded into
     * one : the base hands back a plain object, the models hand back a hydrated
     * one, and a frozen copy may carry either. A list is deliberately none of
     * them : a database replaces an array wholesale, so nothing of the previous
     * one survives and there is nothing to empty.
     *
     * @param mixed $value The value to read.
     *
     * @return array<array-key,mixed>|null The associative array it merges as, or null.
     */
    private function merging( mixed $value ) :?array
    {
        if ( is_object( $value ) )
        {
            $value = toAssociativeArray( $value , strict : true ) ;
        }

        return is_array( $value ) && !array_is_list( $value ) ? $value : null ;
    }
}
