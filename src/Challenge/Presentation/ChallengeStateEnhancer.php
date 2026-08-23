<?php

namespace Supamask\Challenge\Presentation;

/**
 * Adds presentation-only button state transitions and the optional client-side
 * proof-of-work solver. Verification remains server-authoritative.
 */
final class ChallengeStateEnhancer
{
    public static function enhance(
        string $html,
        string $state = 'challenge',
        ?string $redirect = null,
        ?string $nonce = null,
        ?string $powNonce = null,
        ?int $powDifficulty = null,
    ): string {
        $checkingLabel = ContentCatalogue::randomCheckingLabel();
        $nonceAttribute = $nonce !== null ? ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"' : '';
        $successLabel = ContentCatalogue::randomSuccessLabel();
        $redirectJson = $redirect === null ? 'null' : self::json($redirect);
        $powEnabled = $powNonce !== null && $powDifficulty !== null;
        $powNonceJson = $powEnabled ? self::json($powNonce) : 'null';
        $powDifficultyJson = $powEnabled ? (string) $powDifficulty : 'null';

        $html = self::ensurePowField($html, $powEnabled);
        $preparing = $state === 'challenge';

        $preparingMarkup = $preparing ? self::preparingMarkup() : '';

        $script = '<script' . $nonceAttribute . '>(function(){'
            . ($preparing ? self::preparingScript() : '')
            . 'var forms=document.querySelectorAll("form");'
            . 'if(!forms.length)return;'
            . 'var form=forms[forms.length-1],button=form.querySelector("button[type=submit]")||form.querySelector("button");'
            . 'if(!button)return;'
            . 'var spans=button.querySelectorAll("span"),spinner=spans.length?spans[0]:null,label=spans.length>1?spans[spans.length-1]:null;'
            . 'var checking=' . self::json($checkingLabel) . ',success=' . self::json($successLabel) . ';'
            . 'var setLabel=function(value){if(label){label.textContent=value;}else{button.textContent=value;}};'
            . 'var hideSpinner=function(){if(!spinner)return;spinner.classList.add("sf-hidden");spinner.style.display="none";};'
            . 'var showSpinner=function(){if(!spinner)return;spinner.classList.remove("sf-hidden");spinner.style.display="inline-block";};'
            . 'var styleSuccess=function(){var bg=document.body.getAttribute("data-supamask-bg")||getComputedStyle(document.body).backgroundColor||"#f5f5f5";var m=bg.match(/rgba?\\((\\d+)\\s*,\\s*(\\d+)\\s*,\\s*(\\d+)/),h=bg.match(/^#([0-9a-f]{6})$/i),text="#222222";if(h){var n=parseInt(h[1],16),r=Math.max(0,(n>>16)*.32|0),g=Math.max(0,((n>>8)&255)*.32|0),b=Math.max(0,(n&255)*.32|0);text="rgb("+r+","+g+","+b+")";}else if(m){var r=Math.max(0,Math.round(Number(m[1])*.32)),g=Math.max(0,Math.round(Number(m[2])*.32)),b=Math.max(0,Math.round(Number(m[3])*.32));text="rgb("+r+","+g+","+b+")";}button.style.background=bg;button.style.backgroundImage="none";button.style.color=text;button.style.cursor="default";button.style.opacity="1";if(label){label.style.opacity=".62";}};'
            . 'var state=' . self::json($state) . ';'
            . 'if(state==="success"){hideSpinner();button.disabled=true;setLabel(success);styleSuccess();if(' . $redirectJson . '!==null){setTimeout(function(){window.location.replace(' . $redirectJson . ');},1000);}return;}'
            . 'if(state==="retry"){hideSpinner();button.disabled=false;button.type="submit";setLabel("Try once more");}'
            . 'var busy=false;form.addEventListener("submit",function(event){'
            . 'if(busy){event.preventDefault();return;}'
            . 'busy=true;event.preventDefault();button.disabled=true;showSpinner();setLabel(checking);'
            . 'var submit=function(){HTMLFormElement.prototype.submit.call(form);};'
            . ($powEnabled ? 'var nonce=' . $powNonceJson . ',difficulty=' . $powDifficultyJson . ',tokenInput=form.querySelector("input[name=token]"),powInput=form.querySelector("input[name=pow_counter]");'
                . 'if(!tokenInput||!powInput){busy=false;button.disabled=false;hideSpinner();setLabel("Try once more");return;}'
                . 'var meets=function(bytes,bits){var full=Math.floor(bits/8),rem=bits%8,i;if(bits<=0)return true;for(i=0;i<full;i++){if(bytes[i]!==0)return false;}return rem===0||((bytes[full]>>(8-rem))===0);};'
                . self::proofOfWorkSolverScript()
                . 'solve().then(function(value){powInput.value=value;submit();}).catch(function(){busy=false;button.disabled=false;hideSpinner();setLabel("Try once more");});'
                : 'setTimeout(submit,2000);')
            . '});'
            . '})();</script>';

        if (stripos($html, '</body>') !== false) {
            $result = preg_replace('/<\/body>/i', $preparingMarkup . $script . '</body>', $html, 1);
            return is_string($result) ? $result : $html;
        }

        return $html . $preparingMarkup . $script;
    }

    private static function ensurePowField(string $html, bool $enabled): string
    {
        if (!$enabled || stripos($html, 'name="pow_counter"') !== false || stripos($html, "name='pow_counter'") !== false) {
            return $html;
        }

        $field = '<input type="hidden" name="pow_counter" value="">';
        $result = preg_replace('/(<form\b[^>]*>)/i', '$1' . $field, $html, 1);

        return is_string($result) ? $result : $html;
    }

    private static function preparingMarkup(): string
    {
        return '<div id="sm-preparing-screen" class="sm-preparing-wrap" aria-live="polite">'
            . '<div class="sm-preparing-content"><div class="sm-preparing-spinner" aria-hidden="true"></div>'
            . '<p class="sm-preparing-text">Preparing secure session…</p></div></div>'
            . '<style>.sm-preparing-wrap{position:fixed;inset:0;z-index:2147483647;display:flex;align-items:center;justify-content:center;background:#f7f8fa;font-family:system-ui,-apple-system,sans-serif;color:#374151}.sm-preparing-content{text-align:center;padding:24px}.sm-preparing-spinner{width:40px;height:40px;margin:0 auto 16px;border:3px solid #e5e7eb;border-top-color:#3b82f6;border-radius:50%;animation:sm-preparing-spin .75s linear infinite}@keyframes sm-preparing-spin{to{transform:rotate(360deg)}}.sm-preparing-text{font-size:14px;color:#6b7280}</style>';
    }

    private static function preparingScript(): string
    {
        return 'var preparing=document.getElementById("sm-preparing-screen");'
            . 'if(preparing){setTimeout(function(){preparing.remove();},2000);}';
    }

    /**
     * Web Crypto is unavailable on plain HTTP custom hostnames (for example
     * http://aol.local). Keep verification server-side by falling back to a
     * deterministic, ASCII-only SHA-256 implementation for the PoW payload.
     */
    private static function proofOfWorkSolverScript(): string
    {
        return 'var sha=function(s){var r=function(n,x){return(x>>>n)|(x<<(32-n));},h=[],k=[],p=2,c={},i,j,t,w,a,b,d,e,f,g,q,z,x=s.length*8;for(;k.length<64;p++){if(!c[p]){for(i=0;i<313;i+=p)c[i]=p;h.push((Math.pow(p,.5)*4294967296)|0);k.push((Math.pow(p,1/3)*4294967296)|0);}}s+="\\x80";while(s.length%64-56)s+="\\x00";for(i=0;i<s.length;i++){j=s.charCodeAt(i);w[i>>2]|=j<<((3-i)%4)*8;}w[w.length]=x/4294967296|0;w[w.length]=x;for(j=0;j<w.length;){t=w.slice(j,j+=16);a=h.slice(0);for(i=0;i<64;i++){z=t[i-15];q=t[i-2];t[i]=i<16?t[i]:((r(7,z)^r(18,z)^(z>>>3))+t[i-7]+(r(17,q)^r(19,q)^(q>>>10))+t[i-16])|0;z=(r(6,a[4])^r(11,a[4])^r(25,a[4]))+((a[4]&a[5])^((~a[4])&a[6]));q=(r(2,a[0])^r(13,a[0])^r(22,a[0]))+((a[0]&a[1])^(a[0]&a[2])^(a[1]&a[2]));a=[(z+q)|0].concat(a);a[4]=(a[4]+z+a[7]+k[i]+t[i])|0;}for(i=0;i<8;i++)h[i]=(h[i]+a[i])|0;j+=16;}for(i=0,s="";i<8;i++)for(j=3;j>=0;j--)s+=("00000000"+((h[i]>>>(j*8))&255).toString(16)).slice(-2);return s;};'
            . 'var bytes=function(hex){var out=new Uint8Array(32);for(var i=0;i<32;i++)out[i]=parseInt(hex.substr(i*2,2),16);return out;};'
            . 'var digest=function(value){var input=nonce+":"+token+":"+value;if(window.crypto&&window.crypto.subtle&&window.TextEncoder){return window.crypto.subtle.digest("SHA-256",new TextEncoder().encode(input)).then(function(buffer){return new Uint8Array(buffer);});}return Promise.resolve(bytes(sha(input)));};'
            . 'var solve=function(){var counter=0,batch=32,token=tokenInput.value;var next=function(){var jobs=[],start=counter,i;for(i=0;i<batch;i++){(function(value){jobs.push(digest(String(value)).then(function(digestBytes){return {counter:String(value),bytes:digestBytes};}));})(start+i);}counter+=batch;return Promise.all(jobs).then(function(results){for(var j=0;j<results.length;j++){if(meets(results[j].bytes,difficulty)){return results[j].counter;}}if(counter>10000000)throw new Error("proof-of-work search exhausted");return next();});};return next();};';
    }

    private static function json(string $value): string
    {
        return (string) json_encode(
            $value,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
        );
    }
}
