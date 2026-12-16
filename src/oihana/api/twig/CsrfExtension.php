<?php

namespace oihana\api\twig ;

use Slim\Csrf\Guard;

use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;

class CsrfExtension extends AbstractExtension implements GlobalsInterface
{
    /**
     * CsrfExtension constructor.
     * @param Guard $csrf
     */
    public function __construct( Guard $csrf )
    {
        $this->csrf = $csrf;
    }

    /**
     * @var Guard
     */
    protected Guard $csrf;

    public const string CSRF  = 'csrf' ;
    public const string KEYS  = 'keys' ;
    public const string NAME  = 'name' ;
    public const string VALUE = 'value' ;

    /**
     * @return array[]
     */
    public function getGlobals() : array
    {
        return
        [
            self::CSRF =>
            [
                self::KEYS =>
                [
                    self::NAME  => $this->csrf->getTokenNameKey() ,
                    self::VALUE => $this->csrf->getTokenValueKey()
                ],
                self::NAME  => $this->csrf->getTokenName() ,
                self::VALUE => $this->csrf->getTokenValue()
            ]
        ];
    }
}
