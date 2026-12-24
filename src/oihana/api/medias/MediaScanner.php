<?php

namespace oihana\api\medias ;

use oihana\api\medias\exceptions\MediaScannerUnavailableException ;
use oihana\files\exceptions\FileException ;

/**
 * What examines a file before anyone may open it : an antivirus ({@see ClamavScanner}), or another service.
 *
 * An examiner says a file is clean only when it has read it whole and found nothing. In doubt it says so
 * ({@see \oihana\api\medias\enums\MediaScanVerdict::UNEXAMINED}) ; when it cannot work, it throws. A file is never let in by
 * default.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
interface MediaScanner
{
    /**
     * Examines a file. It is neither moved nor changed.
     *
     * @param string $file The path of the file.
     *
     * @return MediaScan What is said of it.
     *
     * @throws FileException                    When the file cannot be read whole.
     * @throws MediaScannerUnavailableException When the examiner gives no verdict : the file is to examine again later.
     */
    public function scan( string $file ) :MediaScan ;

    /**
     * Returns the version of the examiner and of what it knows, as it writes it. It answers, so it works.
     *
     * @return string
     *
     * @throws MediaScannerUnavailableException When the examiner does not answer.
     */
    public function version() :string ;
}
