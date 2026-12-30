<?php

namespace tests\oihana\api\help ;

use oihana\api\help\HelpReader ;
use oihana\exceptions\http\Error404 ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;

/**
 * What is read of the help guides, by their readers and by those who write them.
 *
 * `basket` is online and being corrected, `quotes` is online, `videos` was taken offline, `new` was never published.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpReader::class )]
final class HelpReaderTest extends TestCase
{
    protected function setUp() :void
    {
        $media   = [ '_key' => 'media'   , 'position' => 2 , 'alternateName' => [ 'fr' => 'Médias' ] ] ;
        $selling = [ '_key' => 'selling' , 'position' => 1 , 'alternateName' => [ 'fr' => 'Vendre' , 'en' => 'Selling' ] ] ;
        $draft   = [ 'alternateName' => [ 'fr' => 'Le panier corrigé' ] , 'text' => [ 'fr' => 'Corrigé' ] , 'author' => 'marie' , 'modified' => '2030-01-02T00:00:00.000Z' ] ;

        $this->reader = new HelpReader
        (
            new HelpModel
            (
                [
                    'videos' => self::guide( 'videos' , 'media'   , 1 , HelpGuideStatus::UNPUBLISHED ) ,
                    'quotes' => self::guide( 'quotes' , 'selling' , 2 , HelpGuideStatus::PUBLISHED   ) ,
                    'basket' => self::guide( 'basket' , 'selling' , 1 , HelpGuideStatus::PUBLISHED , $draft ) ,
                    'lost'   => self::guide( 'lost'   , 'gone'    , 1 , HelpGuideStatus::PUBLISHED   ) ,
                    'new'    => [ '_key' => 'new' , 'name' => 'new' , 'about' => 'media' , 'status' => HelpGuideStatus::DRAFT , 'draft' => $draft ] ,
                ] ,
                [ 'media' => $media , 'selling' => $selling ]
            ) ,
            new HelpModel
            ([
                '1' => [ '_key' => '1' , 'isPartOf' => 'basket' , 'datePublished' => '2030-01-01T00:00:00Z' , 'text' => [ 'fr' => 'Avant' ] ] ,
                '2' => [ '_key' => '2' , 'isPartOf' => 'basket' , 'datePublished' => '2030-01-02T00:00:00Z' , 'text' => [ 'fr' => 'Panier' , 'en' => 'Basket' ] ] ,
                '3' => [ '_key' => '3' , 'isPartOf' => 'quotes' , 'datePublished' => '2030-01-03T00:00:00Z' , 'text' => [ 'fr' => 'Devis' ] ] ,
            ]) ,
            'users.model' ,
            'fr'
        ) ;
    }

    /**
     * The reader.
     */
    private HelpReader $reader ;

    public function testAReaderFindsWhatIsOnlineAndIsToldNothingElse() :void
    {
        $guides = $this->reader->guides() ;

        $this->assertSame( [ 'basket' , 'quotes' , 'lost' ] , array_column( $guides , '_key' ) ) ;

        foreach( [ $guides[ 0 ] , $this->reader->guide( 'basket' ) ] as $guide )
        {
            foreach( [ 'draft' , 'keywords' , 'modified' , 'modifiedBy' , 'pending' , 'publishedBy' , 'status' ] as $hidden )
            {
                $this->assertObjectNotHasProperty( $hidden , $guide ) ;
            }
        }

        $this->assertObjectNotHasProperty( 'text' , $guides[ 0 ] ) ;
        $this->assertSame( [ 'fr' => 'Contenu basket' , 'en' => 'Content basket' ] , $this->reader->guide( 'basket' )->text ) ;

        foreach( [ 'videos' , 'new' , 'unknown' ] as $name )
        {
            $this->assertNotFound( fn() => $this->reader->guide( $name ) ) ;
        }
    }

    public function testWhoWritesFindsEverything() :void
    {
        $guides = $this->reader->guides( manage : true ) ;

        $this->assertSame( [ 'basket' , 'quotes' , 'videos' , 'new' , 'lost' ] , array_column( $guides , '_key' ) ) ;
        $this->assertSame( [ true , false , false , false , false ] , array_column( $guides , 'pending' ) ) ;
        $this->assertSame( [ 'fr' => 'Le panier corrigé' ] , $guides[ 0 ]->draft[ 'alternateName' ] ) ;
        $this->assertArrayNotHasKey( 'text' , $guides[ 0 ]->draft ) ;
        $this->assertNull( $guides[ 1 ]->draft ) ;
        $this->assertSame( 'new' , $this->reader->guide( 'new' , manage : true )->name ) ;
        $this->assertSame( [ 'videos' , 'new' ] , array_column( $this->reader->guides( manage : true , about : 'media' ) , '_key' ) ) ;
    }

    public function testOneLanguageIsReadWhenItIsAsked() :void
    {
        $guide = $this->reader->guide( 'basket' , manage : true , language : 'en' ) ;

        $this->assertSame( [ 'Title basket' , 'Content basket' , [ 'cart' ] , 'Selling' ] , [ $guide->alternateName , $guide->text , $guide->keywords , $guide->about[ 'alternateName' ] ] ) ;
        $this->assertSame( 'Le panier corrigé' , $guide->draft[ 'alternateName' ] ) ; // not translated yet

        $this->assertSame( 'Médias' , $this->reader->guide( 'new' , true , 'en' )->about[ 'alternateName' ] ) ;
        $this->assertSame( 'gone' , $this->reader->guide( 'lost' , language : 'en' )->about ) ;
    }

    public function testTheDraftIsReadWithWhatItSays() :void
    {
        $draft = $this->reader->draft( 'basket' ) ;

        $this->assertSame( [ [ 'fr' => 'Corrigé' ] , 'marie' , '2030-01-02T00:00:00.000Z' ] , [ $draft->text , $draft->author , $draft->modified ] ) ;
        $this->assertSame( 'Corrigé' , $this->reader->draft( 'basket' , 'en' )->text ) ;

        $this->assertNotFound( fn() => $this->reader->draft( 'quotes'  ) ) ;
        $this->assertNotFound( fn() => $this->reader->draft( 'unknown' ) ) ;
    }

    public function testTheFormerContentsAreReadTheLastOneFirst() :void
    {
        $revisions = $this->reader->revisions( 'basket' ) ;

        $this->assertSame( [ '2' , '1' ] , array_column( $revisions , '_key' ) ) ;
        $this->assertObjectNotHasProperty( 'text' , $revisions[ 0 ] ) ;
        $this->assertSame( [] , $this->reader->revisions( 'new' ) ) ;
        $this->assertSame( [ 'fr' => 'Avant' ] , $this->reader->revision( 'basket' , '1' )->text ) ;
        $this->assertSame( 'Basket' , $this->reader->revision( 'basket' , '2' , 'en' )->text ) ;

        $this->assertNotFound( fn() => $this->reader->revisions( 'unknown' ) ) ;
        $this->assertNotFound( fn() => $this->reader->revision( 'basket' , '3' ) ) ; // that of another guide
        $this->assertNotFound( fn() => $this->reader->revision( 'basket' , '9' ) ) ;
    }

    /**
     * Asserts that nothing is found.
     */
    private function assertNotFound( callable $read ) :void
    {
        try
        {
            $read() ;
        }
        catch( Error404 $exception )
        {
            $this->assertSame( 'Not found' , $exception->getMessage() ) ;
            return ;
        }

        $this->fail( 'It was found.' ) ;
    }

    /**
     * Returns a guide that was published.
     *
     * @param array<string, mixed>|null $draft
     *
     * @return array<string, mixed>
     */
    private static function guide( string $name , string $about , int $position , string $status , ?array $draft = null ) :array
    {
        return
        [
            '_key'          => $name ,
            'about'         => $about ,
            'alternateName' => [ 'fr' => 'Titre ' . $name , 'en' => 'Title ' . $name ] ,
            'draft'         => $draft ,
            'keywords'      => [ 'fr' => [ 'panier' ] , 'en' => [ 'cart' ] ] ,
            'name'          => $name ,
            'position'      => $position ,
            'status'        => $status ,
            'text'          => [ 'fr' => 'Contenu ' . $name , 'en' => 'Content ' . $name ] ,
        ] ;
    }
}
