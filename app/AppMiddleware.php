<?php

namespace App;

use Fusion\Core\Middleware;
use Fusion\Core\Session;
use Fusion\Core\Flash;

class AppMiddleware extends Middleware
{
    public function before(): bool
    {
        if (!$this->request->isApi() || config('api.session')) {
            if (!Session::isStarted()) {
                Session::start();
            }
            Flash::age();
        }

        // Security headers
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');

        if (!$this->request->isApi()) {
            ob_start();
        }

        return true;
    }

    public function after(): void
    {
        if ($this->request->isApi() || ob_get_level() === 0) {
            return;
        }
        $html = (string)ob_get_clean();
        if (str_contains($html, 'fb-theme-toggle')) {
            $headScript = '<script>(function(){try{var m=localStorage.getItem("fb_theme_mode");if(m==="dark"||m==="light"){document.documentElement.setAttribute("data-theme",m);}}catch(e){}})();</script>';
            $bodyScript = '<script>(function(){try{var t=document.getElementById("fb-theme-toggle");if(!t)return;var lbl=t.querySelector(".theme-toggle-label-text");function cur(){var a=document.documentElement.getAttribute("data-theme");if(a==="dark"||a==="light")return a;return window.matchMedia&&window.matchMedia("(prefers-color-scheme: dark)").matches?"dark":"light";}function sync(mode){document.documentElement.setAttribute("data-theme",mode);t.setAttribute("aria-pressed",mode==="dark"?"true":"false");t.classList.toggle("is-dark",mode==="dark");if(lbl)lbl.textContent=mode==="dark"?"Dark":"Light";}sync(cur());t.addEventListener("click",function(){var next=cur()==="dark"?"light":"dark";try{localStorage.setItem("fb_theme_mode",next);}catch(e){}sync(next);});}catch(e){}})();</script>';
            $html = str_replace('</head>', $headScript . "\n</head>", $html);
            $html = str_replace('</body>', $bodyScript . "\n</body>", $html);
        }
        echo $html;
    }
}