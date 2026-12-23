<?php

namespace oihana\api\medias\controllers\traits ;

use Closure ;
use ImagickException ;
use InvalidArgumentException ;
use LogicException ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\medias\MediaFacts ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;

use org\schema\constants\Schema ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Message\UploadedFileInterface ;

use function oihana\api\medias\helpers\mediaKeptPhotoData ;
use function oihana\api\medias\helpers\mediaUploadCapability ;
use function oihana\core\container\resolveDependency ;

/**
 * The sending of a file into the media library, shared by the controllers that receive one : `POST /medias`, and the
 * sending through a property of a resource.
 *
 * {@see receive()} reads a `multipart/form-data` form — the catalogue, the properties of the record, the folder, the
 * choices on the data of the photo, the file, the picture that shows it —, checks the right to send into the catalogue, then gives the file to the
 * way in ({@see MediaRecorder}). The record is the answer of the way in ; the refusal, an answer of the controller.
 *
 * The record names who sent it ({@see MediaAccountTrait}) : `owner` and `author`, the user who calls ; `service`, the
 * service (M2M) that calls — a service is neither the owner nor the author of a file. The class calls
 * `initializeAccounts()` from its constructor.
 *
 * The class that uses it uses {@see CatalogueRuleTrait} too, builds an authorizer (`buildAuthorizer()`), and answers
 * with `fail()`, as every controller does ; it declares `REJECTION_STATUS`, the status of each reason of a refusal.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaUploadTrait
{
    use MediaAccountTrait ;

    /**
     * The tree of the folders, needed to put a media in a folder.
     */
    protected ?MediaFolders $folders = null ;

    /**
     * What a folder that is not one of the catalogue answers. A closed folder the caller does not enter answers the same.
     */
    private const string FOREIGN_FOLDER = 'The folder must be a folder of the catalogue.' ;

    /**
     * The way in, needed to receive a file.
     */
    protected ?MediaRecorder $recorder = null ;

    /**
     * Whether the folder the fields name, `isPartOf`, is one of a catalogue — true when they name none, or the root.
     *
     * @param array<string,string|null> $fields    The fields of the record.
     * @param string                    $catalogue The key of the catalogue.
     *
     * @return bool
     *
     * @throws LogicException When the fields name a folder and the controller has no tree of the folders.
     */
    protected function inFolderOf( array $fields , string $catalogue ) :bool
    {
        $folder = $fields[ Schema::IS_PART_OF ] ?? null ;

        if ( $folder === null )
        {
            return true ;
        }

        return $this->tree()->belongsTo( $folder , $catalogue ) ;
    }

    /**
     * Sets the way in and the tree of the folders from the options of the controller.
     *
     * @param Container           $container The DI container.
     * @param array<string,mixed> $init      The options of the controller.
     * @param string              $recorder  The option that holds the way in : an instance, or its service.
     * @param string              $folders   The option that holds the tree of the folders : an instance, or its service.
     *
     * @return void
     *
     * @throws DependencyException
     * @throws NotFoundException
     */
    protected function initializeUpload( Container $container , array $init , string $recorder , string $folders ) :void
    {
        $theRecorder = resolveDependency( $init[ $recorder ] ?? null , $container ) ;
        $theFolders  = resolveDependency( $init[ $folders  ] ?? null , $container ) ;

        $this->folders  = $theFolders  instanceof MediaFolders  ? $theFolders  : null ;
        $this->recorder = $theRecorder instanceof MediaRecorder ? $theRecorder : null ;
    }

    /**
     * The path of the folder the fields name, `isPartOf` : the keys of the folders from the root of the catalogue to
     * that folder ({@see MediaFolders::ancestorsOf()}) — `[]` when they name none, or the root.
     *
     * @param array<string,mixed> $fields The fields of the record.
     *
     * @return list<string>
     *
     * @throws LogicException When the fields name a folder and the controller has no tree of the folders.
     */
    protected function pathOf( array $fields ) :array
    {
        $folder = $fields[ Schema::IS_PART_OF ] ?? null ;

        if ( !is_string( $folder ) || $folder === '' )
        {
            return [] ;
        }

        return $this->tree()->ancestorsOf( $folder ) ;
    }

    /**
     * Receives a file sent by a `multipart/form-data` form, and returns the record the way in answers.
     *
     * 1. The form : the key of the catalogue under `catalogue` — it may be left out when `$catalogues` names one only —,
     *    and only the properties of {@see MediaUploadField::RECORD_FIELDS} and `isPartOf`, as text, and the choices on
     *    the data of the photo, `photoData[<data>]` = `keep` or `drop` ({@see mediaKeptPhotoData()}), and what the
     *    sender tells of the file, {@see MediaUploadField::FACT_FIELDS} ({@see MediaFacts}) — a value that cannot be read
     *    answers `422`, one that tells nothing of the type of the file is left aside. Anything else answers `422` ; so
     *    does a catalogue `$catalogues` does not name.
     * 2. The right : the capability {@see mediaUploadCapability()} of the catalogue. Without it, `403` — whether the
     *    catalogue exists or not. With `$readable`, a share that lets the caller send into the folder is enough
     *    ({@see folderDenial()}) : `404` for a folder he does not read. The rules of the catalogue hold all the same.
     * 3. The folder, `isPartOf` : the key of a folder of the catalogue — else `422`. Absent or empty, the root of the
     *    catalogue. A closed folder asks for a share that lets the caller send into it, whatever his capability : `403`,
     *    or the answer of a folder that is not there when he does not enter it. A choice on the data of the photo that
     *    names a data the media library does not know, or is neither `keep` nor `drop`, answers `422` too.
     * 4. The file, one only, under `file` : none answers `422` ; one larger than what PHP takes answers `413`.
     *    So does the picture that shows a file that is not an image, optional, under `thumbnail`.
     * 5. The file is moved to a temporary file, given to the way in ({@see MediaRecorder}) as `uploaded` — with the
     *    name the client gives it, which tells the type of a text and is not kept, the types `$mimeTypes` of the
     *    property, the rules `$photoRules` on the data of the photo, who sends it : `owner` and `author` the user who
     *    calls, `service` the service (M2M) that calls —, the path of its folder, `ancestors` ({@see pathOf()}), and
     *    the closed folder it lies in, `closedIn` ; then removed, whatever happens. The picture goes the same way.
     * 6. A refusal of the way in answers with the status of `REJECTION_STATUS`, and its reason under `reason`.
     *
     * @param Request|null          $request    The request.
     * @param Response|null         $response   The response.
     * @param mixed                 $failure    Set to the answer of a failure — a response, or null without one.
     * @param bool                  $reused     Set to true when the rule `reuse` returns the record that already
     *                                          held the file.
     * @param list<string>          $catalogues The catalogues the file may enter ; none, any.
     * @param array<string, string> $photoRules The rules of a property on the data of the photo, which only narrow
     *                                          those of the catalogue.
     * @param Closure(string):bool|null $readable Whether the caller reads the record of a key. Given, a share lets him
     *                                          send ; the rule `reuse` then returns only a record he reads — a file held
     *                                          by another gets a new record. Null, the capability only.
     * @param list<string>          $mimeTypes  The types a property takes ; none, those of the catalogue.
     *
     * @return object|null The record ; null on a failure.
     *
     * @throws FileException    When the file sent cannot be read.
     * @throws ImagickException When the picture that shows the file cannot be written again.
     * @throws LogicException   When the controller has no way in, or no temporary file can be made, or the form names
     *                          a folder and the controller has no tree of the folders.
     * @throws StorageException When the file cannot be stored.
     */
    protected function receive
    (
        ?Request  $request ,
        ?Response $response ,
        mixed     &$failure ,
        bool      &$reused    = false ,
        array     $catalogues = [] ,
        array     $photoRules = [] ,
        ?Closure  $readable   = null ,
        array     $mimeTypes  = []
    )
    :?object
    {
        $failure  = null ;
        $reused   = false ;
        $recorder = $this->recorder ?? throw new LogicException( 'The controller needs the way in to receive a file.' ) ;

        $form = $request?->getParsedBody() ;
        $form = is_array( $form ) ? $form : [] ;

        $catalogue = $form[ MediaUploadField::CATALOGUE ] ?? ( count( $catalogues ) === 1 ? $catalogues[ 0 ] : null ) ;

        $choices = $form[ MediaUploadField::PHOTO_DATA ] ?? [] ;

        unset( $form[ MediaUploadField::CATALOGUE ] , $form[ MediaUploadField::PHOTO_DATA ] ) ;

        if ( !is_string( $catalogue ) || $catalogue === '' )
        {
            $failure = $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The form must name the catalogue under "%s".' , MediaUploadField::CATALOGUE ) ) ;
            return null ;
        }

        if ( $catalogues !== [] && !in_array( $catalogue , $catalogues , true ) )
        {
            $failure = $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The catalogue "%s" is not one the file may enter here : %s.' , $catalogue , implode( ', ' , $catalogues ) ) ) ;
            return null ;
        }

        $unknown = array_diff( array_map( strval( ... ) , array_keys( $form ) ) , [ ...MediaUploadField::RECORD_FIELDS , ...MediaUploadField::FACT_FIELDS , Schema::IS_PART_OF ] ) ;

        if ( $unknown !== [] )
        {
            $failure = $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The form holds fields a media does not take : %s.' , implode( ', ' , $unknown ) ) ) ;
            return null ;
        }

        $fields = [] ;

        foreach ( $form as $field => $value )
        {
            if ( !is_string( $value ) )
            {
                $failure = $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The field "%s" must be a text.' , $field ) ) ;
                return null ;
            }

            $value = trim( $value ) ;

            if ( $value !== '' )
            {
                $fields[ (string) $field ] = $value ;
            }
        }

        $told = array_flip( MediaUploadField::FACT_FIELDS ) ;

        try
        {
            $facts = new MediaFacts( array_intersect_key( $fields , $told ) ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $failure = $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() ) ;
            return null ;
        }

        $fields = array_diff_key( $fields , $told ) ;

        $authorizer = $this->buildAuthorizer( $request ) ;

        $capable    = $authorizer !== null && $authorizer( mediaUploadCapability( $catalogue ) ) === true ;

        $folder = $fields[ Schema::IS_PART_OF ] ?? null ;
        $denial = match ( true )
        {
            $folder === null                => $capable ? null : HttpStatusCode::FORBIDDEN ,
            !$capable && $readable === null => HttpStatusCode::FORBIDDEN ,
            default                         => $this->folderDenial( $request , $this->tree() , $folder , $capable ) ,
        } ;

        if ( $denial !== null )
        {
            $failure = $this->fail
            (
                $request ,
                $response ,
                $denial ,
                $denial === HttpStatusCode::UNPROCESSABLE_ENTITY ? self::FOREIGN_FOLDER : sprintf( 'Sending into the catalogue "%s" is not allowed.' , $catalogue )
            ) ;

            return null ;
        }

        if ( !$this->inFolderOf( $fields , $catalogue ) )
        {
            $failure = $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , self::FOREIGN_FOLDER ) ;
            return null ;
        }

        if ( !is_array( $choices ) )
        {
            $failure = $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The choices on the data of the photo are given as "%s[<data>]".' , MediaUploadField::PHOTO_DATA ) ) ;
            return null ;
        }

        $rules = $this->catalogues->get( $catalogue ) ;

        if ( $rules !== null )
        {
            try
            {
                mediaKeptPhotoData( $rules , $choices , $photoRules ) ;
            }
            catch ( InvalidArgumentException $exception )
            {
                $failure = $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , $exception->getMessage() ) ;
                return null ;
            }
        }

        $file      = self::uploadedFile( $request , MediaUploadField::FILE      ) ;
        $thumbnail = self::uploadedFile( $request , MediaUploadField::THUMBNAIL ) ;

        if ( $file === null )
        {
            $failure = $this->fail( $request , $response , HttpStatusCode::UNPROCESSABLE_ENTITY , sprintf( 'The form must hold one file under "%s".' , MediaUploadField::FILE ) ) ;
            return null ;
        }

        foreach ( [ $file , $thumbnail ] as $sent )
        {
            $error = $sent?->getError() ?? UPLOAD_ERR_OK ;

            if ( $error !== UPLOAD_ERR_OK )
            {
                $failure = $this->refuseUpload( $request , $response , $error ) ;
                return null ;
            }
        }

        $account  = $this->account( $request ) ;
        $closedIn = $folder === null ? null : $this->tree()->closedInOf( $folder ) ;

        $fields =
        [
            ...$fields ,
            Schema::OWNER        => $account ,
            Schema::AUTHOR       => $account ,
            MediaProp::SERVICE   => $this->service() ,
            MediaProp::ANCESTORS => $this->pathOf( $fields ) ,
            ...( $closedIn === null ? [] : [ MediaProp::CLOSED_IN => $closedIn ] ) ,
        ] ;

        $temporary = self::temporaryFile() ;
        $picture   = null ;

        try
        {
            $file->moveTo( $temporary ) ;

            if ( $thumbnail !== null )
            {
                $picture = self::temporaryFile() ;

                $thumbnail->moveTo( $picture ) ;
            }

            $media = $recorder->record
            (
                catalogue  : $catalogue ,
                file       : $temporary ,
                provenance : MediaProvenance::UPLOADED ,
                fields     : $fields ,
                reused     : $reused ,
                photoData  : $choices ,
                photoRules : $photoRules ,
                reusable   : $capable ? null : $readable ,
                filename   : $file->getClientFilename() ,
                mimeTypes  : $mimeTypes ,
                facts      : $facts ,
                thumbnail  : $picture
            ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $failure = $this->fail
            (
                $request ,
                $response ,
                static::REJECTION_STATUS[ $rejection->reason ] ?? HttpStatusCode::UNPROCESSABLE_ENTITY ,
                $rejection->getMessage() ,
                [ Output::REASON => $rejection->reason ]
            ) ;

            return null ;
        }
        finally
        {
            foreach ( [ $temporary , $picture ] as $path )
            {
                if ( $path !== null && is_file( $path ) )
                {
                    unlink( $path ) ;
                }
            }
        }

        if ( !is_object( $media ) )
        {
            $failure = $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'The way in wrote no record.' ) ;
            return null ;
        }

        $key = $media->{ Schema::_KEY } ?? null ;

        if ( !$reused && $folder !== null && is_string( $key ) )
        {
            $this->tree()->settle( MediaShareObject::MEDIA , $key , $folder , $closedIn ) ;
        }

        return $media ;
    }

    /**
     * Answers a file PHP could not receive : `413` when it is larger than what PHP takes, `400` when only a part of it came,
     * `500` else.
     *
     * @param Request|null  $request  The request.
     * @param Response|null $response The response.
     * @param int           $error    The error, one of the `UPLOAD_ERR_*` constants.
     *
     * @return mixed The response ; null without one.
     */
    protected function refuseUpload( ?Request $request , ?Response $response , int $error ) :mixed
    {
        return match ( $error )
        {
            UPLOAD_ERR_INI_SIZE ,
            UPLOAD_ERR_FORM_SIZE => $this->fail( $request , $response , HttpStatusCode::PAYLOAD_TOO_LARGE , 'The file is larger than what the server takes.' ) ,
            UPLOAD_ERR_PARTIAL   => $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'The file was only partly received.' ) ,
            default              => $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , sprintf( 'The file could not be received (error %d).' , $error ) ) ,
        } ;
    }

    /**
     * Makes the temporary file a file sent is moved to. The caller removes it.
     *
     * @return string Its path.
     *
     * @throws LogicException When it cannot be made.
     */
    protected static function temporaryFile() :string
    {
        $temporary = tempnam( sys_get_temp_dir() , MediaProvenance::UPLOADED ) ;

        return $temporary === false ? throw new LogicException( 'No temporary file can be made to receive a media.' ) : $temporary ;
    }

    /**
     * Returns the tree of the folders.
     *
     * @return MediaFolders
     *
     * @throws LogicException When the controller has none.
     */
    protected function tree() :MediaFolders
    {
        return $this->folders ?? throw new LogicException( 'The controller needs the tree of the folders to put a media in a folder.' ) ;
    }

    /**
     * Returns the file a form holds under a name.
     *
     * @param Request|null $request The request.
     * @param string       $field   The name, one of {@see MediaUploadField}.
     *
     * @return UploadedFileInterface|null Null when the form holds none, or several.
     */
    protected static function uploadedFile( ?Request $request , string $field ) :?UploadedFileInterface
    {
        $file = $request?->getUploadedFiles()[ $field ] ?? null ;

        return $file instanceof UploadedFileInterface && $file->getError() !== UPLOAD_ERR_NO_FILE ? $file : null ;
    }
}
