<?php

namespace oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;

use DI\Container ;

use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\MediaShareRights ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Operator ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use function oihana\api\medias\helpers\mediaFolderCondition ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\core\container\resolveDependency ;
use function oihana\core\strings\key ;

/**
 * What a share link lets read : the folder shared and what lies under it, at any depth, out of the trash and of any
 * other closed folder — the queries of the folders and of the media a visitor reads.
 *
 * The class that uses it calls {@see initializeTree()} from its constructor.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\controllers\traits
 */
trait MediaShareTreeTrait
{
    /**
     * The bind variable of the closed folder shared.
     */
    public const string BIND_CLOSED_IN = 'mediaSharePublicClosedIn' ;

    /**
     * The bind variable of the folder read.
     */
    public const string BIND_FOLDER = 'mediaSharePublicFolder' ;

    /**
     * The bind variable of the nature of the media read.
     */
    public const string BIND_NATURE = 'mediaSharePublicNature' ;

    /**
     * The bind variable of the folders whose names are read : those of a path, those of the media a search finds.
     */
    public const string BIND_PATH = 'mediaSharePublicPath' ;

    /**
     * The bind variable of the folder what is read lies under, at any depth.
     */
    public const string BIND_UNDER = 'mediaSharePublicUnder' ;

    /**
     * The fields read of a folder ; `ancestors` and `closedIn` are never served.
     */
    public const array FOLDER_FIELDS =
    [
        Schema::_KEY         => Filter::DEFAULT ,
        Schema::NAME         => Filter::DEFAULT ,
        MediaProp::ANCESTORS => Filter::DEFAULT ,
        MediaProp::CLOSED_IN => Filter::DEFAULT ,
    ] ;

    /**
     * The option of the model of the folders : a {@see GetModel} that is a {@see ListModel} too, or its service.
     */
    public const string FOLDERS = 'folders' ;

    /**
     * The fields read of a media, whatever is done with it : to send its file, to weigh an archive.
     */
    public const array MEDIA_FIELDS =
    [
        Schema::_KEY            => Filter::DEFAULT  ,
        Schema::ADDITIONAL_TYPE => Filter::DEFAULT  ,
        Schema::CONTENT_SIZE    => Filter::DEFAULT  ,
        Schema::ENCODING_FORMAT => Filter::DEFAULT  ,
        Schema::HEIGHT          => Filter::DEFAULT  ,
        Schema::IS_PART_OF      => Filter::DEFAULT  ,
        Schema::NAME            => Filter::DEFAULT  ,
        Schema::SHA256          => Filter::DEFAULT  ,
        Schema::WIDTH           => Filter::DEFAULT  ,
        MediaProp::ANCESTORS    => Filter::DEFAULT  ,
        MediaProp::CATALOGUE    => Filter::DEFAULT  ,
        MediaProp::COMPANIONS   => Filter::DEFAULT  ,
        MediaProp::CLOSED_IN    => Filter::DEFAULT  ,
        MediaProp::NATURE       => Filter::DEFAULT  ,
        MediaProp::STORAGE      => Filter::DEFAULT  ,
        MediaProp::TRASHED      => Filter::DATETIME ,
    ] ;

    /**
     * The option of the model of the media : a {@see CountModel}, {@see GetModel} and {@see ListModel}, or its service.
     */
    public const string MEDIAS = 'medias' ;

    /**
     * The fields read of a media that is shown ; {@see mediaOf()} says which are served.
     *
     * 🚨 The texts of a record are never among them — its caption, its description, its keywords : they were written for
     * those who hold an account, or by the camera, and whoever shares a file may not have read them.
     */
    public const array SHOWN_FIELDS =
    [
        ...self::MEDIA_FIELDS ,
        Schema::DURATION        => Filter::DEFAULT ,
        Schema::NUMBER_OF_PAGES => Filter::DEFAULT ,
        MediaProp::PEAKS        => Filter::DEFAULT ,
    ] ;

    /**
     * The order of what a folder holds : by name, the key next so that no page repeats a media.
     */
    public const string SORT = Schema::NAME . Char::COMMA . Schema::_KEY ;

    /**
     * The model of the folders.
     */
    protected GetModel&ListModel $folders ;

    /**
     * The model of the media.
     */
    protected CountModel&GetModel&ListModel $medias ;

    /**
     * Reads the models of the media and of the folders from the options of the controller : {@see self::MEDIAS} and
     * {@see self::FOLDERS}.
     *
     * @param Container            $container The container.
     * @param array<string, mixed> $init      The options of the controller.
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws InvalidArgumentException Without the models of the media and of the folders.
     * @throws NotFoundExceptionInterface
     */
    protected function initializeTree( Container $container , array $init ) :static
    {
        $folders = resolveDependency( $init[ self::FOLDERS ] ?? null , $container ) ;
        $medias  = resolveDependency( $init[ self::MEDIAS  ] ?? null , $container ) ;

        if ( !$medias instanceof CountModel || !$medias instanceof GetModel || !$medias instanceof ListModel || !$folders instanceof GetModel || !$folders instanceof ListModel )
        {
            throw new InvalidArgumentException( 'The controller of a visitor needs the models of the media and of the folders.' ) ;
        }

        $this->folders = $folders ;
        $this->medias  = $medias ;

        return $this ;
    }

    /**
     * Returns the condition of what lies in the same closed folder as a folder a visitor reads — in none, for one that is
     * not closed.
     *
     * @param object       $folder The folder.
     * @param array<mixed> $binds  The bind variables of the query, by reference.
     *
     * @return string
     *
     * @throws BindException
     */
    private static function beside( object $folder , array &$binds ) :string
    {
        $closedIn = MediaShareRights::keyOf( $folder->{ MediaProp::CLOSED_IN } ?? null ) ;

        return equal( key( MediaProp::CLOSED_IN , AQL::DOC ) , $closedIn === Char::EMPTY ? AQL::NULL : aqlBind( $closedIn , $binds , self::BIND_CLOSED_IN ) ) ;
    }

    /**
     * Returns a folder a link opens : the folder shared, or one under it, out of any other closed folder.
     *
     * @param object $shared The folder shared.
     * @param string $key    The key of the folder asked for.
     *
     * @return object|null Null when it is not there.
     */
    private function folderIn( object $shared , string $key ) :?object
    {
        $folder = $key === Char::EMPTY ? null : $this->folders->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => self::FOLDER_FIELDS ,
            Arango::VALUE        => $key ,
        ]) ;

        $root = self::text( $shared , Schema::_KEY ) ;

        return is_object( $folder ) && self::isBeside( $folder , $shared ) && ( $key === $root || self::isUnder( $folder , $root ) ) ? $folder : null ;
    }

    /**
     * Returns what is served of folders whose keys are known, in no order.
     *
     * @param array<mixed> $keys The keys.
     *
     * @return array<array-key, array<string,mixed>> By key ; a folder that is not there is left out.
     *
     * @throws BindException
     */
    private function foldersNamed( array $keys ) :array
    {
        $keys = array_values( array_unique( array_filter( $keys , is_string( ... ) ) ) ) ;

        if ( $keys === [] )
        {
            return [] ;
        }

        $binds = [] ;
        $names = [] ;
        $found = $this->folders->list
        ([
            Arango::CONDITIONS   => [ in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $keys , $binds , self::BIND_PATH ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FOLDER_FIELDS ,
        ]) ;

        foreach ( $found as $folder )
        {
            if ( is_object( $folder ) )
            {
                $names[ self::text( $folder , Schema::_KEY ) ] = self::folderOf( $folder ) ;
            }
        }

        return $names ;
    }

    /**
     * Returns the folders a folder holds, by name, the closed ones left out.
     *
     * @param object $folder The folder, with the fields of {@see self::FOLDER_FIELDS}.
     *
     * @return list<array<string,mixed>>
     *
     * @throws BindException
     */
    private function foldersOf( object $folder ) :array
    {
        $binds      = [] ;
        $conditions =
        [
            mediaFolderCondition( self::text( $folder , Schema::_KEY ) , $binds , self::BIND_FOLDER ) ,
            self::beside( $folder , $binds ) ,
        ] ;

        $folders = $this->folders->list
        ([
            Arango::BINDS        => $binds ,
            Arango::CONDITIONS   => $conditions ,
            Arango::QUERY_FIELDS => self::FOLDER_FIELDS ,
            Arango::SORT         => self::SORT ,
        ]) ;

        return array_map( self::folderOf( ... ) , array_values( array_filter( $folders , is_object( ... ) ) ) ) ;
    }

    /**
     * Returns the folders under a folder, at any depth, the closed ones left out, with what they hold.
     *
     * @param object $folder The folder, with the fields of {@see self::FOLDER_FIELDS}.
     *
     * @return list<object> The folders, with the fields of {@see self::FOLDER_FIELDS}.
     *
     * @throws BindException
     */
    private function foldersUnder( object $folder ) :array
    {
        $binds   = [] ;
        $folders = $this->folders->list
        ([
            Arango::CONDITIONS   => [ self::under( self::text( $folder , Schema::_KEY ) , $binds ) , self::beside( $folder , $binds ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FOLDER_FIELDS ,
            Arango::SORT         => self::SORT ,
        ]) ;

        return array_values( array_filter( $folders , is_object( ... ) ) ) ;
    }

    /**
     * Whether a document lies in the same closed folder as another, or both in none.
     *
     * @param object $document The document.
     * @param object $other    The other.
     *
     * @return bool
     */
    private static function isBeside( object $document , object $other ) :bool
    {
        return MediaShareRights::keyOf( $document->{ MediaProp::CLOSED_IN } ?? null ) === MediaShareRights::keyOf( $other->{ MediaProp::CLOSED_IN } ?? null ) ;
    }

    /**
     * Whether a document lies in a folder, at any depth.
     *
     * @param object $document The document.
     * @param string $folder   The key of the folder.
     *
     * @return bool
     */
    private static function isUnder( object $document , string $folder ) :bool
    {
        $ancestors = $document->{ MediaProp::ANCESTORS } ?? null ;

        return is_array( $ancestors ) && in_array( $folder , $ancestors , true ) ;
    }

    /**
     * Returns a media a link opens : the one shared, or one that lies in the folder shared, at any depth ; hosted here,
     * out of the trash and of any other closed folder.
     *
     * @param object               $link   The link.
     * @param object               $shared Its object.
     * @param string               $key    The key of the media.
     * @param array<string, mixed> $fields The fields read : {@see self::MEDIA_FIELDS}, or {@see self::SHOWN_FIELDS}.
     *
     * @return object|null Null when it is not there.
     */
    private function mediaIn( object $link , object $shared , string $key , array $fields = self::MEDIA_FIELDS ) :?object
    {
        $media = $key === Char::EMPTY ? null : $this->medias->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => $fields ,
            Arango::VALUE        => $key ,
        ]) ;

        if ( !is_object( $media ) || !self::isBeside( $media , $shared ) || ( $media->{ MediaProp::TRASHED } ?? null ) !== null || self::text( $media , MediaProp::NATURE ) !== MediaNature::HOSTED )
        {
            return null ;
        }

        $object = self::text( $link , MediaShareLinkField::OBJECT ) ;
        $covers = self::text( $link , MediaShareLinkField::TYPE ) === MediaShareObject::MEDIA ? $key === $object : self::isUnder( $media , $object ) ;

        return $covers ? $media : null ;
    }

    /**
     * Returns the media a visitor reads under a folder, at any depth.
     *
     * @param object $folder The folder, with the fields of {@see self::FOLDER_FIELDS}.
     *
     * @return array{0: list<object>, 1: int} The media — no more than one beyond what an archive holds —, and how many there
     *                                        are in all.
     *
     * @throws BindException
     */
    private function mediasUnder( object $folder ) :array
    {
        $binds = [] ;
        $init  =
        [
            Arango::CONDITIONS => [ self::under( self::text( $folder , Schema::_KEY ) , $binds ) , ...self::readable( $folder , $binds ) ] ,
            Arango::BINDS      => $binds ,
        ] ;

        $medias = array_values( array_filter
        (
            $this->medias->list( [ ...$init , Arango::LIMIT => $this->archiver->maxFiles + 1 , Arango::QUERY_FIELDS => self::MEDIA_FIELDS , Arango::SORT => self::SORT ] ) ,
            is_object( ... )
        ) ) ;

        return [ $medias , count( $medias ) > $this->archiver->maxFiles ? $this->medias->count( $init ) : count( $medias ) ] ;
    }

    /**
     * Returns the folders from the one shared down to a folder, both in it.
     *
     * @param string $shared The key of the folder shared.
     * @param object $folder The folder.
     *
     * @return list<array<string,mixed>>
     *
     * @throws BindException
     */
    private function pathOf( string $shared , object $folder ) :array
    {
        $ancestors = $folder->{ MediaProp::ANCESTORS } ?? null ;
        $ancestors = is_array( $ancestors ) ? array_values( $ancestors ) : [] ;
        $start     = array_search( $shared , $ancestors , true ) ;

        if ( $start === false )
        {
            return [ self::folderOf( $folder ) ] ;
        }

        $keys  = array_slice( $ancestors , $start ) ;
        $names = $this->foldersNamed( $keys ) ;
        $path  = [] ;

        foreach ( $keys as $key )
        {
            if ( is_string( $key ) && isset( $names[ $key ] ) )
            {
                $path[] = $names[ $key ] ;
            }
        }

        return [ ...$path , self::folderOf( $folder ) ] ;
    }

    /**
     * Returns the conditions of the media a visitor reads in a folder : hosted here, out of the trash and of any other
     * closed folder.
     *
     * @param object       $folder The folder.
     * @param array<mixed> $binds  The bind variables of the query, by reference.
     *
     * @return list<string>
     *
     * @throws BindException
     */
    private static function readable( object $folder , array &$binds ) :array
    {
        return
        [
            mediaTrashCondition() ,
            self::beside( $folder , $binds ) ,
            equal( key( MediaProp::NATURE , AQL::DOC ) , aqlBind( MediaNature::HOSTED , $binds , self::BIND_NATURE ) ) ,
        ] ;
    }

    /**
     * Returns the condition of what lies under a folder, at any depth.
     *
     * @param string       $key   The key of the folder.
     * @param array<mixed> $binds The bind variables of the query, by reference.
     *
     * @return string
     *
     * @throws BindException
     */
    private static function under( string $key , array &$binds ) :string
    {
        return in( aqlBind( $key , $binds , self::BIND_UNDER ) , key( MediaProp::ANCESTORS . Operator::ARRAY_EXPANSION , AQL::DOC ) ) ;
    }
}
