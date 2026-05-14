<?php
namespace Nestaddons;
/**
 * The admin class
 */
class Admin
{
    /**
     * Initialize the class
     */
    public function __construct()
    { 
     
    
        new Plugins\Header();
        new Plugins\Sticky_Header();
        new Plugins\Footer();
        new Plugins\Megamenu();
        new Plugins\Popup();
        new Core\Functions();
        new Woocom\Woocomfunctions();
   
        new Woocom\Notice\Notice();
     
    }
}
