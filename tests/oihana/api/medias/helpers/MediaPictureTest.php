<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaPicture ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaPicture ;

/**
 * Tests of {@see mediaPicture()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaPictureTest extends TestCase
{
    /**
     * A picture kept with a media.
     */
    private const array THUMBNAIL =
    [
        MediaCompanion::ROLE    => MediaCompanionRole::THUMBNAIL ,
        Schema::SHA256          => 'bb' ,
        Schema::ENCODING_FORMAT => 'image/webp' ,
        Schema::WIDTH           => 905 ,
        Schema::HEIGHT          => 1280 ,
    ] ;

    /**
     * @return array<string, array{array<string, mixed>, MediaPicture|null}>
     */
    public static function medias() :array
    {
        $kept = new MediaPicture( 'bb' , 'image/webp' , 905 , 1280 ) ;

        return
        [
            'a photo'                            => [ [ Schema::ENCODING_FORMAT => 'image/jpeg' , Schema::SHA256 => 'aa' , Schema::WIDTH => 800 , Schema::HEIGHT => 600 ] , new MediaPicture( 'aa' , 'image/jpeg' , 800 , 600 ) ] ,
            'a photo that was not measured'      => [ [ Schema::ENCODING_FORMAT => 'image/jpeg' , Schema::SHA256 => 'aa' ] , new MediaPicture( 'aa' , 'image/jpeg' ) ] ,
            'a photo shows itself'               => [ [ Schema::ENCODING_FORMAT => 'image/jpeg' , Schema::SHA256 => 'aa' , MediaProp::COMPANIONS => [ self::THUMBNAIL ] ] , new MediaPicture( 'aa' , 'image/jpeg' ) ] ,
            'a photo without its hash'           => [ [ Schema::ENCODING_FORMAT => 'image/jpeg' , MediaProp::COMPANIONS => [ self::THUMBNAIL ] ] , null ] ,
            'a photo whose hash is empty'        => [ [ Schema::ENCODING_FORMAT => 'image/jpeg' , Schema::SHA256 => '' ] , null ] ,
            'a PDF and its picture'              => [ [ Schema::ENCODING_FORMAT => 'application/pdf' , Schema::SHA256 => 'aa' , MediaProp::COMPANIONS => [ self::THUMBNAIL ] ] , $kept ] ,
            'a drawing and its picture'          => [ [ Schema::ENCODING_FORMAT => 'image/svg+xml' , Schema::SHA256 => 'aa' , MediaProp::COMPANIONS => [ self::THUMBNAIL ] ] , $kept ] ,
            'a video, its dimensions left aside' => [ [ Schema::ENCODING_FORMAT => 'video/mp4' , Schema::SHA256 => 'aa' , Schema::WIDTH => 1920 , Schema::HEIGHT => 1080 , MediaProp::COMPANIONS => [ self::THUMBNAIL ] ] , $kept ] ,
            'a PDF without a picture'            => [ [ Schema::ENCODING_FORMAT => 'application/pdf' , Schema::SHA256 => 'aa' ] , null ] ,
            'a file kept for something else'     => [ [ Schema::ENCODING_FORMAT => 'video/mp4' , MediaProp::COMPANIONS => [ [ ...self::THUMBNAIL , MediaCompanion::ROLE => 'subtitles' ] ] ] , null ] ,
            'a picture that is not an image'     => [ [ Schema::ENCODING_FORMAT => 'video/mp4' , MediaProp::COMPANIONS => [ [ ...self::THUMBNAIL , Schema::ENCODING_FORMAT => 'image/svg+xml' ] ] ] , null ] ,
            'a media without a type'             => [ [ MediaProp::COMPANIONS => [ self::THUMBNAIL ] ] , $kept ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $media
     */
    #[DataProvider( 'medias' )]
    public function testTheImageTheCopiesAreMadeFrom( array $media , ?MediaPicture $expected ) :void
    {
        $this->assertEquals( $expected , mediaPicture( (object) $media ) ) ;
    }
}
