<?php

spl_autoload_register('autoload');

//disable output buffering
if (ob_get_level()) ob_end_clean();

error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);

if(!defined('FFMPEG_BINARY'))
    define('FFMPEG_BINARY','ffmpeg');

/**
 * The Architect function is the main controller 
 * who will decide what to do with any given URL
 * by feeding it to the other controllers
 */
function architect($u)
{

    // check if client address is allowed
    if($u[0] == '' || $u[0] == '/')
    {
        $forbidden = false;
        if(defined('ALLOWED_SUBNET') && !isIPAllowedBySubnet(getUserIP(), ALLOWED_SUBNET))
        {
            $forbidden = true;
        }
        return renderTemplate('index.html.php',['main'=>renderTemplate('main.html.php',['forbidden'=>$forbidden])]);
    }

    if($u[0] == 'report')
    {
        $reports = getReports();
        $alreadyreported = [];
        $o = [];
        foreach($reports as $report)
            $alreadyreported = array_merge($alreadyreported, $report['hashes']);
        if(isset($_POST['urls']) && isset($_POST['note']))
        {
            $urls = $_POST['urls'];
            $note = $_POST['note'];

            $hashes = [];

            foreach(explode("\n", $urls) as $url)
            {
                $url = trim($url);
                if(!$url) continue;
                if(!startsWith(strtolower($url), strtolower(URL))){
                    $o[] = 'Skipped '.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').', because it does not start with the base URL: '.htmlspecialchars(URL, ENT_QUOTES, 'UTF-8');
                    continue; // we only accept URLs that start with the base URL
                }
                $parts = explode('/', $url);
                foreach($parts as $part)
                {
                    if(!mightBeAHash($part)) continue;
                    if(!isExistingHash($part)) continue;
                    else {
                        $hash = $part;
                        if(!in_array($hash, $alreadyreported))
                            $hashes[] = $hash;
                        else
                            $o[] = 'Skipped '.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').', because already reported';
                        break;
                    }
                }
            }

            if(count($hashes) == 0)
            {
                return renderTemplate('index.html.php',['main'=>implode("<br/>",$o)."<div class='alert alert-danger'>No new URLs were reported</div>"]);
            }

            $id = addReport($hashes, $note);
            return renderTemplate('index.html.php',['main'=>implode("<br/>",$o)."<div class='alert alert-success'><strong>Report ID: $id</strong><br>Your report contained ".count($hashes)." verified file(s) and has been submitted.</div>"]);
        }
        else
        {
            return renderTemplate('index.html.php',['main'=>renderTemplate('report.form.html.php')]);
        }
    }

    // admin logic
    if($u[0] == 'admin' && defined('ADMIN_PASSWORD') && ADMIN_PASSWORD != '')
    {
        // block checks
        if (defined('ALLOWED_SUBNET') && !isIPAllowedBySubnet(getUserIP(), ALLOWED_SUBNET))
            return;
        session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict']);
        switch($u[1]){
            case 'rebuild-meta':
                if(!$_SESSION['admin']) {
                    header('Location: /admin');
                    return;
                }
                return renderTemplate('index.html.php',['main'=>'<code><pre>'.rebuildMeta().'</pre></code>']);
            case 'stats':
                if(!$_SESSION['admin']) {
                    header('Location: /admin');
                    return;
                }
                if(isset($u[2]) && $u[2] === 'delete' && isset($u[3])) {
                    $hash = $u[3];
                    deleteHash($hash);
                    if(isset($GLOBALS['redis']) && $GLOBALS['redis'])
                        $GLOBALS['redis']->hDel('stats:index', $hash);
                    return; // empty response — HTMX removes the row
                }
                if(isset($u[2]) && $u[2] === 'data') {
                    // HTMX fragment — return bare tbody rows, no layout wrapper
                    $page   = max(1, (int)($_GET['page'] ?? 1));
                    $sort   = $_GET['sort'] ?? 'uploaded';
                    $dir    = $_GET['dir']  ?? 'desc';
                    $q      = $_GET['q']    ?? '';
                    if(isCacheStale()) rebuildStatsCache();
                    $result = getStatsPage($page, $sort, $dir, $q);
                    return renderTemplate('admin.stats-table.html.php', $result);
                }
                if(isCacheStale()) rebuildStatsCache();
                $builtAt = isset($GLOBALS['redis']) && $GLOBALS['redis']
                    ? (int)$GLOBALS['redis']->get('stats:built_at')
                    : 0;
                return renderTemplate('index.html.php',['main'=>renderTemplate('admin.stats.html.php',['built_at'=>$builtAt])]);
            case 'logs':
                if(!$_SESSION['admin']) {
                    header('Location: /admin');
                    return;
                }
                if(in_array($u[2], ['app','error','views'])) {
                    $type    = $u[2];
                    $filter  = $u[3] ?? false;
                    $perPage = 200;
                    $page    = max(1, (int)($_GET['page'] ?? 1));
                    $allLogs = array_reverse(getLogs($type, $filter));
                    $total   = count($allLogs);
                    $total_pages = max(1, (int)ceil($total / $perPage));
                    $page    = min($page, $total_pages);
                    $logs    = array_slice($allLogs, ($page - 1) * $perPage, $perPage);
                    return renderTemplate('index.html.php',['main'=>renderTemplate('admin.logs-table.html.php',[
                        'type'        => $type,
                        'filter'      => $filter,
                        'logs'        => $logs,
                        'page'        => $page,
                        'total_pages' => $total_pages,
                        'total'       => $total,
                        'perPage'     => $perPage,
                    ])]);
                }
                return renderTemplate('index.html.php',['main'=>renderTemplate('admin.logs.html.php')]);
            case 'reports':
                if(!$_SESSION['admin']) {
                    header('Location: /admin');
                    return;
                }
                if($u[2]=='delete'){
                    $hash = $u[3];
                    deleteHash($hash);
                }
                return renderTemplate('index.html.php',['main'=>renderTemplate('admin.reports.html.php',['reports'=>getReports()])]);
            default:
                if($_REQUEST['password'] && $_REQUEST['password']== ADMIN_PASSWORD)
                {
                    $_SESSION['admin'] = true;
                }
                if($_SESSION['admin'])
                {
                    if(isset($_REQUEST['logout']))
                    {
                        unset($_SESSION['admin']);
                        session_destroy();
                    }
                }
                return renderTemplate('index.html.php',['main'=>renderTemplate('admin.html.php')]);
        }
    }

    //check cache
    if(isset($GLOBALS['redis']))
    {
        $cache_data = $GLOBALS['redis']->get('cache:byurl:'.implode('/',$u));
        if($cache_data)
        {
            list($cc, $hash) = explode(';', $cache_data);
            if(defined('LOG_VIEWS') && LOG_VIEWS===true)
                addToLog(getUserIP()."\tviewed\t$hash\tFrom cache. Agent:\t".$_SERVER['HTTP_USER_AGENT']."\tref:\t".$_SERVER['HTTP_REFERER'], ROOT.DS.'logs/views.log');
            if($hash !== '1')
                recordView($hash);
            else //if it's a dynamic image, we count how many times this url was served
                $GLOBALS['redis']->incr("served:".implode('/',$u));
            return (new $cc())->handleHash($hash,$u);
        }
    }

    //check all parts of the URL for a valid hash
    $hash = false;
    $sc = getStorageControllers();
    foreach($u as $el)
    {
        if(isExistingHash($el))
        {
            $hash = $el;
            if(defined('LOG_VIEWS') && LOG_VIEWS===true)
                addToLog(getUserIP()."\tviewed\t$hash\tIt was locally found. Agent:\t".$_SERVER['HTTP_USER_AGENT']."\tref:\t".$_SERVER['HTTP_REFERER'], ROOT.DS.'logs/views.log');
            break;
        }
        // if we don't have a hash yet but the element looks like it could be a hash
        if($hash === false && mightBeAHash($el))
        {
            foreach($sc as $contr)
            {
                $c = new $contr();

                if($c->isEnabled()===true && $c->hashExists($el))
                {
                    $hash = $el;
                    $tmpfile = getTempFilePath('pull');
                    $c->pullFile($hash,$tmpfile);
                    if(!file_exists($tmpfile)) continue;
                    storeFile($tmpfile,$hash,true);

                    if(defined('LOG_VIEWS') && LOG_VIEWS===true)
                        addToLog(getUserIP()."\tviewed\t$hash\tIt was found in Storage Controller $contr. Agent:\t".$_SERVER['HTTP_USER_AGENT']."\tref:\t".$_SERVER['HTTP_REFERER'], ROOT.DS.'logs/views.log');
                    
                    break; // we break here because we already have the file. no need to check other storage controllers
                }
                else if($c->isEnabled()===true && defined('ENCRYPTION_KEY') && ENCRYPTION_KEY !='' && $c->hashExists($el.'.enc')) //this is an encrypted file. Let's decrypt it
                {
                    $hash = $el.'.enc';
                    $encfile = getTempFilePath('pull');
                    $c->pullFile($hash,$encfile);
                    if(!file_exists($encfile)) continue;
                    $enc = new Encryption;
                    $hash = substr($hash,0,-4);
                    $tmpfile = getTempFilePath('pull');
                    $enc->decryptFile($encfile, $tmpfile,base64_decode(ENCRYPTION_KEY));

                    storeFile($tmpfile,$hash,true);
                    unlink($encfile);

                    if(defined('LOG_VIEWS') && LOG_VIEWS===true)
                        addToLog(getUserIP()."\tviewed\t$hash\tIt was found encrypted in Storage Controller $contr. Agent:\t".$_SERVER['HTTP_USER_AGENT']."\tref:\t".$_SERVER['HTTP_REFERER'], ROOT.DS.'logs/views.log');

                    break; // we break here because we already have the file. no need to check other storage controllers
                }
            }

        }
        // if it's still false, we only have one hope: Maybe it's from a dynamic controller and the cache hasn't been created yet
        else if($hash===false)
        {
            foreach(loadAllContentControllers(true) as $cc)
            {
                if((new $cc)::ctype=='dynamic' &&  in_array((new $cc)->getRegisteredExtensions()[0],$u) )
                {
                    if(defined('LOG_VIEWS') && LOG_VIEWS===true)
                        addToLog(getUserIP()." requested ".implode("/",$u)."\tIt's a dynamic image handled by  $cc. Agent:\t".$_SERVER['HTTP_USER_AGENT']."\tref:\t".$_SERVER['HTTP_REFERER'], ROOT.DS.'logs/views.log');
                    $hash = true;
                    break;
                }
            }
        }
    }


    //we didn't find a hash. send error 404
    if($hash===false)
    {
        http_response_code(404);
        die("404");
    }
    else
    {
        //ok we have a valid hash.

        //is the user requesting this file to be deleted?
        foreach($u as $el)
        {
            if(startsWith($el,'delete_'))
            {
                $code = substr($el,7);
                if(isValidDeleteCode($hash,$code) || (defined('MASTER_DELETE_IP') && isMasterDeleteIP(getUserIP(), MASTER_DELETE_IP)) )
                {
                    addToLog(getUserIP()." deleted $hash\tIt was deleted by the user\t".$_SERVER['HTTP_USER_AGENT'], ROOT.DS.'logs/deletes.log');
                    deleteHash($hash);
                    if(isset($GLOBALS['redis']))
                    {
                        $GLOBALS['redis']->del('cache:byurl:'.implode('/',$u));
                        addToLog("Deleting cache for URL \t".implode('/',$u)." because $hash was deleted");
                    }
                    exit($hash.' deleted successfully');
                }
            }
        }
        
        
        //Now let's check the extension to find out which controller will be handling this request
        $extension = pathinfo($hash, PATHINFO_EXTENSION);

        
        foreach(loadAllContentControllers(true) as $cc)
        {
            if( 
                ((new $cc)::ctype=='dynamic' &&  in_array((new $cc)->getRegisteredExtensions()[0],$u)) || 
                ((new $cc)::ctype=='static' && in_array($extension,(new $cc)->getRegisteredExtensions()))
            )
            {
                //cache it so we don't have to check again
                if(isset($GLOBALS['redis']))
                {
                    $GLOBALS['redis']->set('cache:byurl:'.implode('/',$u),"$cc;$hash");
                    addToLog("Caching URL \t".implode('/',$u)."\thash: $hash\tto content controller: $cc");
                    if($hash!==true)
                        recordView($hash);
                    else //if it's a dynamic image, we count how many times this url was served
                        $GLOBALS['redis']->incr("served:".implode('/',$u));
                }
                return (new $cc())->handleHash($hash,$u);
            }
        }

        http_response_code(404);
        die("404");
    }

    //var_dump($u);
}

function storageControllerUpload($hash)
{
    // Lets' check all storage controllers and tell them that a new file was uploaded
    $sc = getStorageControllers();
    $allgood = true;
    $uploadedhash =$hash;
    foreach($sc as $contr)
    {
        $controller = new $contr();
        if($controller->isEnabled()===true)
        {
            $source = getDataDir().DS.$hash.DS.$hash;
            if(defined('ENCRYPTION_KEY') && ENCRYPTION_KEY) //ok so we got an encryption key which means we'll store only  the encrypted file
            {
                $enc = new Encryption;
                $encoded_file = ROOT.DS.'tmp'.DS.$hash.'.enc';
                $enc->encryptFile($source,$encoded_file,base64_decode(ENCRYPTION_KEY));
                $controller->pushFile($encoded_file,$hash.'.enc');
                unlink($encoded_file);
                $uploadedhash = $hash.'.enc';
            }
            else // not encrypted
                $controller->pushFile($source,$hash);

            //let's check if the file is really there. If not, queue it for later
            if(!$controller->hashExists($uploadedhash))
            {
                $allgood = false;
                $queuefile=ROOT.DS.'tmp'.DS.'controllerqueue.txt';
                if(!file_exists($queuefile) || !stringInFile($hash,$queuefile))
                {
                    $fp=fopen($queuefile,'a');
                    if($fp)
                    {
                        fwrite($fp,$hash."\n");
                        fclose($fp);
                    }
                }
            }
        }
            
    }

    return $allgood;
}

// a file's content changed in place (API update): storage controllers that won't
// overwrite an existing object (eg the alt folder) get the old copy removed first,
// then the new one is pushed like a fresh upload
function storageControllerReplace($hash)
{
    foreach(getStorageControllers() as $contr)
    {
        $controller = new $contr();
        if($controller->isEnabled()!==true) continue;
        //both names, like deleteHash(): the copy may predate an ENCRYPTION_KEY change
        foreach([$hash, $hash.'.enc'] as $storedName)
            if($controller->hashExists($storedName))
                $controller->deleteFile($storedName);
    }

    return storageControllerUpload($hash);
}

function stringInFile($string,$file)
{
    $handle = is_file($file) ? @fopen($file, 'r') : false;
    if(!$handle) return false;
    $found = false;
    while (($line = fgets($handle)) !== false) {
        if(trim($line)==$string) { $found = true; break; }
    }
    fclose($handle);
    return $found;
}

function getNewHash($type,$length=10)
{
	while(1)
	{
		$hash = getRandomString($length).'.'.$type;
        if(!isHashTaken($hash)) return $hash;
        $length++;
	}
}

function isExistingHash($hash)
{
    if(!trim($hash)) return false;
    return is_dir(getDataDir().DS.$hash);
}

/**
 * Like isExistingHash(), but also asks every enabled storage controller.
 *
 * isExistingHash() only checks the local data dir, which is correct for
 * routing/serving (a hash pulled from a storage controller gets synced
 * locally before it's used there). But that means it's blind to a hash
 * that only exists in a storage controller (e.g. uploaded via a different
 * node in a scaled deployment) — so a newly generated or custom hash could
 * collide with, and overwrite, someone else's file that simply hasn't been
 * pulled to this node yet. Use this wherever a hash is about to be claimed
 * for a new upload.
 */
function isHashTaken($hash)
{
    if(isExistingHash($hash)) return true;

    foreach(getStorageControllers() as $contr)
    {
        $c = new $contr();
        if($c->isEnabled()===true && $c->hashExists($hash)) return true;
    }
    return false;
}

function mightBeAHash($string)
{
	$len = strlen($string);
	$dot = strpos($string,'.');
    if(substr_count($string,'.')!=1) return false;
    if(!$dot) return false;
    $afterdot = substr($string,$dot+1);

    //@todo: maybe pull all allowed types and compare to afterdot
    return ($afterdot && strlen($afterdot)>=2 && strlen($afterdot)<=5 );
}

function autoload($className)
{
    if (file_exists(ROOT . DS . 'src'. DS . 'interfaces' . DS . strtolower($className) . '.interface.php'))
        require_once(ROOT . DS . 'src'. DS . 'interfaces' . DS . strtolower($className) . '.interface.php');
    if ($className=='Encryption')
        require_once(__DIR__ . DS . 'encryption.php');
}

function renderTemplate($template,$variables=[],$basepath=ROOT.'/src')
{
    ob_start();
    if(is_array($variables))
        extract($variables);
    if(file_exists($basepath.DS.'templates'.DS.$template.'.php'))
        include($basepath.DS.'templates'.DS.$template.'.php');
    else if(file_exists($basepath.DS.'templates'.DS.$template))
        include($basepath.DS.'templates'.DS.$template);
    $rendered = ob_get_contents();
    ob_end_clean();

    return $rendered;
}

function getExtensionOfFilename($file)
{
    return pathinfo($file, PATHINFO_EXTENSION);
}

function sizeStringToWidthHeight($size)
{
	if(!$size || !isSize($size)) return false;
	if(!is_numeric($size))
        $size = explode('x',$size);

    if(is_array($size))
    {
        $maxwidth = $size[0];
        $maxheight = $size[1];
    }
    else if($size)
    {
        $maxwidth = $size;
        $maxheight = $size;
    }
	
	return array('width'=>$maxwidth,'height'=>$maxheight);
}

function sanatizeString($string)
{
    return preg_replace("/[^a-zA-Z0-9._\-]+/", "", $string);
}

function renderSize($byte)
{
    if($byte < 1024) {
        $result = round($byte, 2). ' Byte';
    }elseif($byte < pow(1024, 2)) {
        $result = round($byte/1024, 2).' KB';
    }elseif($byte >= pow(1024, 2) and $byte < pow(1024, 3)) {
        $result = round($byte/pow(1024, 2), 2).' MB';
    }elseif($byte >= pow(1024, 3) and $byte < pow(1024, 4)) {
        $result = round($byte/pow(1024, 3), 2).' GB';
    }elseif($byte >= pow(1024, 4) and $byte < pow(1024, 5)) {
        $result = round($byte/pow(1024, 4), 2).' TB';
    }elseif($byte >= pow(1024, 5) and $byte < pow(1024, 6)) {
        $result = round($byte/pow(1024, 5), 2).' PB';
    }elseif($byte >= pow(1024, 6) and $byte < pow(1024, 7)) {
        $result = round($byte/pow(1024, 6), 2).' EB';
    }

        return $result;
}

/**
 * MIME type with charset of a file, eg "image/png; charset=binary", or false.
 * Uses PHP's fileinfo and only shells out to the "file" command if fileinfo
 * is missing or has no answer.
 */
function detectMimeWithCharset($file)
{
    if(!is_file($file)) return false;

    $type = false;
    if(class_exists('finfo'))
    {
        try {
            $type = (new finfo(FILEINFO_MIME))->file($file);
        } catch (\Throwable $e) {
            $type = false;
        }
    }
    if(!$type && strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN')
        $type = @exec("file -bi " . escapeshellarg($file));

    if($type && strpos($type,'/')!==false && strpos($type,';')!==false)
        return $type;
    return false;
}

function getTypeOfFile($url)
{
    $type = detectMimeWithCharset($url);
    if(!$type) return false;
    if(startsWith($type,'text')) return 'text';
	$arr = explode(';', trim($type));
	if(count($arr)>1)
	{
		$a2 = explode('/', $arr[0]);
		$type = $a2[1];
	}
	else
	{
		$a2 = explode('/', $type);
		$type = $a2[1];
    }
    
    if($type=='octet-stream')
        if((new VideoController())->isProperMP4($url)) return 'mp4';
    if($type=='mp4')
        if(!(new VideoController())->isProperMP4($url))
		    return false;
	
	return $type;
}

function isFolderWritable($dir){return is_writable($dir);}

// unpredictable path in ROOT/tmp. Temp names must never derive from user input (eg the
// basename of an upload URL): two requests sharing a name could swap each other's file
// between validation and storeFile(), bypassing mime/sha1/naughty-list checks
function getTempFilePath($prefix='pt')
{
    return ROOT.DS.'tmp'.DS.$prefix.'_'.bin2hex(random_bytes(16));
}

function getRandomString($length=32, $keyspace = '0123456789abcdefghijklmnopqrstuvwxyz')
{
    $str = '';
    $max = (function_exists('mb_strlen') ? mb_strlen($keyspace, '8bit') : strlen($keyspace)) - 1;
    for ($i = 0; $i < $length; ++$i) {
        $str .= $keyspace[random_int(0, $max)];
    }
    return $str;
}
function startsWith($haystack,$needle)
{
    $length = strlen($needle);
    return (substr($haystack,0,$length) === $needle);
}
function endswith($string, $test) {
    if(!$string || !$test) return false;
    $strlen = strlen($string);
    $testlen = strlen($test);
    if ($testlen > $strlen) return false;
    return substr_compare($string, $test, $strlen - $testlen, $testlen) === 0;
}

function getUserIP()
{
    return resolveClientIP($_SERVER, defined('TRUSTED_PROXIES') ? TRUSTED_PROXIES : '');
}

/**
 * Works out the client IP for a request.
 *
 * Forwarding headers are client-controlled, so they are only believed when the
 * peer that sent them is a proxy we trust:
 *  - X-Forwarded-For: only if the connection comes from TRUSTED_PROXIES. The
 *    list is walked right to left, skipping trusted proxies, so entries a
 *    client put in front of it are never used.
 *  - CF-Connecting-IP: only if the peer (after resolving trusted proxies) is a
 *    Cloudflare edge address.
 * Everything else gets REMOTE_ADDR. Client-IP is never used.
 *
 * @param array  $server          $_SERVER (or a stand-in for tests)
 * @param string $trustedProxies  comma separated IPs / CIDR ranges
 */
function resolveClientIP(array $server, string $trustedProxies = '')
{
    $ip = $server['REMOTE_ADDR'] ?? '';

    if($trustedProxies !== '' && !empty($server['HTTP_X_FORWARDED_FOR']) && ipMatchesList($ip, $trustedProxies))
    {
        $hops = array_reverse(array_map('trim', explode(',', $server['HTTP_X_FORWARDED_FOR'])));
        foreach($hops as $hop)
        {
            if(!filter_var($hop, FILTER_VALIDATE_IP)) break;
            $ip = $hop;
            if(!ipMatchesList($hop, $trustedProxies)) break;
        }
    }

    if(_cloudflare_Requests_Check($server) && _cloudflare_CheckIP($ip)
        && filter_var($server['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP))
        return $server['HTTP_CF_CONNECTING_IP'];

    return $ip;
}

/**
 * True if $ip matches one of the comma separated entries in $list. An entry is
 *  - a CIDR range (10.0.0.0/8, fd00::/8)
 *  - a plain IP, meaning exactly that address (/32 or /128)
 *  - a hostname, meaning every address it currently resolves to, each as a
 *    single address. Lookups are cached, see resolveHostnameCached()
 * Unlike isIPInRange() an entry of the other address family, with a broken
 * mask or a hostname that doesn't resolve never matches.
 *
 * @param callable|null $resolver  fn(string $host): string[] - for tests
 */
function ipMatchesList($ip, string $list, ?callable $resolver = null)
{
    if(!filter_var($ip, FILTER_VALIDATE_IP)) return false;
    $isV6 = strpos($ip, ':') !== false;

    foreach(array_filter(array_map('trim', explode(',', $list))) as $entry)
    {
        $parts = explode('/', $entry, 2);
        $net = $parts[0];

        if(!filter_var($net, FILTER_VALIDATE_IP))
        {
            // not an IP: a hostname, unless it carries a mask
            if(count($parts) == 2 || !filter_var($net, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) continue;
            $resolved = $resolver ? $resolver($net) : resolveHostnameCached($net);
            foreach($resolved as $resolvedIP)
                if(filter_var($resolvedIP, FILTER_VALIDATE_IP) && inet_pton($resolvedIP) === inet_pton($ip)) return true;
            continue;
        }

        if((strpos($net, ':') !== false) !== $isV6) continue;
        $maxBits = $isV6 ? 128 : 32;
        $bits = count($parts) == 2 ? $parts[1] : (string)$maxBits;
        if(!ctype_digit($bits) || (int)$bits > $maxBits) continue;
        if(isIPInRange($ip, $net.'/'.$bits)) return true;
    }
    return false;
}

/**
 * ALLOWED_SUBNET check: an empty setting allows everyone, otherwise the IP has
 * to match an entry (CIDR range, plain IP or hostname - see ipMatchesList()).
 */
function isIPAllowedBySubnet($ip, $allowedSubnet)
{
    if(trim((string)$allowedSubnet) === '') return true;
    return ipMatchesList($ip, (string)$allowedSubnet);
}

/**
 * MASTER_DELETE_IP check: may this IP delete any file without a delete code?
 * An empty setting allows nobody; entries as in ipMatchesList().
 */
function isMasterDeleteIP($ip, $masterDeleteIP)
{
    if(trim((string)$masterDeleteIP) === '') return false;
    return ipMatchesList($ip, (string)$masterDeleteIP);
}

/**
 * Resolves a hostname to all its IPv4 and IPv6 addresses, cached on disk so a
 * request doesn't wait on DNS: the name is looked up at most once per $ttl
 * seconds. If a refresh fails the last known addresses stay in use and the
 * lookup is retried after a minute; a name that never resolved yields [].
 *
 * @param callable|null $lookup    fn(string $host): string[] - for tests
 * @param string|null   $cacheDir  defaults to ROOT/tmp
 * @param int|null      $now       unix time - for tests
 * @return string[]
 */
function resolveHostnameCached($host, $ttl = 300, ?callable $lookup = null, $cacheDir = null, $now = null)
{
    $host = strtolower($host);
    $now = $now ?? time();
    $file = ($cacheDir ?? ROOT.DS.'tmp').DS.'dnscache_'.sha1($host).'.json';

    $cached = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    $known = (is_array($cached) && is_array($cached['ips'] ?? null)) ? $cached['ips'] : [];
    if(is_array($cached) && $now < (int)($cached['recheck'] ?? 0))
        return $known;

    $ips = $lookup ? $lookup($host) : lookupHostnameIPs($host);
    $ips = array_values(array_unique(array_filter((array)$ips, fn($ip) => (bool)filter_var($ip, FILTER_VALIDATE_IP))));

    if($ips)
        $record = ['ips' => $ips, 'recheck' => $now + $ttl];
    else
        $record = ['ips' => $known, 'recheck' => $now + min(60, $ttl)];

    @file_put_contents($file, json_encode($record), LOCK_EX);
    return $record['ips'];
}

/**
 * All A and AAAA addresses of a hostname. gethostbynamel() is asked as well
 * because it honours /etc/hosts, which dns_get_record() does not.
 *
 * @return string[]
 */
function lookupHostnameIPs($host)
{
    $ips = [];
    foreach((array)@dns_get_record($host, DNS_A | DNS_AAAA) as $record)
    {
        if(!empty($record['ip']))   $ips[] = $record['ip'];
        if(!empty($record['ipv6'])) $ips[] = $record['ipv6'];
    }
    foreach((array)@gethostbynamel($host) as $ip)
        if($ip) $ips[] = $ip;
    return array_values(array_unique($ips));
}

// checks the list of uploaded files for this hash
function sha1Exists($sha1)
{
    $shafile = getDataDir().DS.'sha1.csv';

    if(!file_exists($shafile)) touch($shafile);
    $handle = fopen($shafile, "r");
    if ($handle) {
        while (($line = fgets($handle)) !== false) {
            if(substr($line,0,40)===$sha1) return trim(substr($line,41));
        }

        fclose($handle);
    }
    return false;
}

//adds new sha to  the hash list
function addSha1($hash,$sha1)
{
    if(!$sha1 || !$hash) return false;
    if(sha1Exists($sha1)) return;
    $fp = fopen(getDataDir().DS.'sha1.csv','a');
    if($fp)
    {
        fwrite($fp,"$sha1;$hash\n");
        fclose($fp);
    }
    return true;
}

// drops the "<sha1>;<hash>" line from the sha1 index, eg when a file's content is
// replaced: otherwise uploading the old content again would be deduplicated onto a
// hash that no longer serves it. Only the exact pair is removed, so the same sha1
// pointing at a different hash stays.
function removeSha1($hash,$sha1)
{
    if(!$sha1 || !$hash) return false;
    $shafile = getDataDir().DS.'sha1.csv';
    if(!file_exists($shafile)) return false;

    $fp = fopen($shafile,'c+');
    if(!$fp) return false;
    flock($fp,LOCK_EX);

    $kept = '';
    $removed = false;
    while(($line = fgets($fp)) !== false)
    {
        if(rtrim($line,"\r\n")===$sha1.';'.$hash)
            $removed = true;
        else
            $kept .= $line;
    }

    if($removed)
    {
        ftruncate($fp,0);
        rewind($fp);
        fwrite($fp,$kept);
        fflush($fp);
    }

    flock($fp,LOCK_UN);
    fclose($fp);
    return $removed;
}

function isSize($var)
{
	if(is_numeric($var)) return true;
	$a = explode('x',$var);
	if(count($a)!=2 || !is_numeric($a[0]) || !is_numeric($a[1])) return false;
	
	return true;
}

function isColor($var)
{
    if(strlen($var)==6 && ctype_xdigit($var)) return true;
    else
    {
        $col = color_name_to_hex($var);
        if($col) return true;
        else return false;
    }
}

function color_name_to_hex($color_name)
    {
        // standard 147 HTML color names
        $colors  =  array(
            'aliceblue'=>'F0F8FF',
            'antiquewhite'=>'FAEBD7',
            'aqua'=>'00FFFF',
            'aquamarine'=>'7FFFD4',
            'azure'=>'F0FFFF',
            'beige'=>'F5F5DC',
            'bisque'=>'FFE4C4',
            'black'=>'000000',
            'blanchedalmond '=>'FFEBCD',
            'blue'=>'0000FF',
            'blueviolet'=>'8A2BE2',
            'brown'=>'A52A2A',
            'burlywood'=>'DEB887',
            'cadetblue'=>'5F9EA0',
            'chartreuse'=>'7FFF00',
            'chocolate'=>'D2691E',
            'coral'=>'FF7F50',
            'cornflowerblue'=>'6495ED',
            'cornsilk'=>'FFF8DC',
            'crimson'=>'DC143C',
            'cyan'=>'00FFFF',
            'darkblue'=>'00008B',
            'darkcyan'=>'008B8B',
            'darkgoldenrod'=>'B8860B',
            'darkgray'=>'A9A9A9',
            'darkgreen'=>'006400',
            'darkgrey'=>'A9A9A9',
            'darkkhaki'=>'BDB76B',
            'darkmagenta'=>'8B008B',
            'darkolivegreen'=>'556B2F',
            'darkorange'=>'FF8C00',
            'darkorchid'=>'9932CC',
            'darkred'=>'8B0000',
            'darksalmon'=>'E9967A',
            'darkseagreen'=>'8FBC8F',
            'darkslateblue'=>'483D8B',
            'darkslategray'=>'2F4F4F',
            'darkslategrey'=>'2F4F4F',
            'darkturquoise'=>'00CED1',
            'darkviolet'=>'9400D3',
            'deeppink'=>'FF1493',
            'deepskyblue'=>'00BFFF',
            'dimgray'=>'696969',
            'dimgrey'=>'696969',
            'dodgerblue'=>'1E90FF',
            'firebrick'=>'B22222',
            'floralwhite'=>'FFFAF0',
            'forestgreen'=>'228B22',
            'fuchsia'=>'FF00FF',
            'gainsboro'=>'DCDCDC',
            'ghostwhite'=>'F8F8FF',
            'gold'=>'FFD700',
            'goldenrod'=>'DAA520',
            'gray'=>'808080',
            'green'=>'008000',
            'greenyellow'=>'ADFF2F',
            'grey'=>'808080',
            'honeydew'=>'F0FFF0',
            'hotpink'=>'FF69B4',
            'indianred'=>'CD5C5C',
            'indigo'=>'4B0082',
            'ivory'=>'FFFFF0',
            'khaki'=>'F0E68C',
            'lavender'=>'E6E6FA',
            'lavenderblush'=>'FFF0F5',
            'lawngreen'=>'7CFC00',
            'lemonchiffon'=>'FFFACD',
            'lightblue'=>'ADD8E6',
            'lightcoral'=>'F08080',
            'lightcyan'=>'E0FFFF',
            'lightgoldenrodyellow'=>'FAFAD2',
            'lightgray'=>'D3D3D3',
            'lightgreen'=>'90EE90',
            'lightgrey'=>'D3D3D3',
            'lightpink'=>'FFB6C1',
            'lightsalmon'=>'FFA07A',
            'lightseagreen'=>'20B2AA',
            'lightskyblue'=>'87CEFA',
            'lightslategray'=>'778899',
            'lightslategrey'=>'778899',
            'lightsteelblue'=>'B0C4DE',
            'lightyellow'=>'FFFFE0',
            'lime'=>'00FF00',
            'limegreen'=>'32CD32',
            'linen'=>'FAF0E6',
            'magenta'=>'FF00FF',
            'maroon'=>'800000',
            'mediumaquamarine'=>'66CDAA',
            'mediumblue'=>'0000CD',
            'mediumorchid'=>'BA55D3',
            'mediumpurple'=>'9370D0',
            'mediumseagreen'=>'3CB371',
            'mediumslateblue'=>'7B68EE',
            'mediumspringgreen'=>'00FA9A',
            'mediumturquoise'=>'48D1CC',
            'mediumvioletred'=>'C71585',
            'midnightblue'=>'191970',
            'mintcream'=>'F5FFFA',
            'mistyrose'=>'FFE4E1',
            'moccasin'=>'FFE4B5',
            'navajowhite'=>'FFDEAD',
            'navy'=>'000080',
            'oldlace'=>'FDF5E6',
            'olive'=>'808000',
            'olivedrab'=>'6B8E23',
            'orange'=>'FFA500',
            'orangered'=>'FF4500',
            'orchid'=>'DA70D6',
            'palegoldenrod'=>'EEE8AA',
            'palegreen'=>'98FB98',
            'paleturquoise'=>'AFEEEE',
            'palevioletred'=>'DB7093',
            'papayawhip'=>'FFEFD5',
            'peachpuff'=>'FFDAB9',
            'peru'=>'CD853F',
            'pink'=>'FFC0CB',
            'plum'=>'DDA0DD',
            'powderblue'=>'B0E0E6',
            'purple'=>'800080',
            'red'=>'FF0000',
            'rosybrown'=>'BC8F8F',
            'royalblue'=>'4169E1',
            'saddlebrown'=>'8B4513',
            'salmon'=>'FA8072',
            'sandybrown'=>'F4A460',
            'seagreen'=>'2E8B57',
            'seashell'=>'FFF5EE',
            'sienna'=>'A0522D',
            'silver'=>'C0C0C0',
            'skyblue'=>'87CEEB',
            'slateblue'=>'6A5ACD',
            'slategray'=>'708090',
            'slategrey'=>'708090',
            'snow'=>'FFFAFA',
            'springgreen'=>'00FF7F',
            'steelblue'=>'4682B4',
            'tan'=>'D2B48C',
            'teal'=>'008080',
            'thistle'=>'D8BFD8',
            'tomato'=>'FF6347',
            'turquoise'=>'40E0D0',
            'violet'=>'EE82EE',
            'wheat'=>'F5DEB3',
            'white'=>'FFFFFF',
            'whitesmoke'=>'F5F5F5',
            'yellow'=>'FFFF00',
            'yellowgreen'=>'9ACD32');

        $color_name = strtolower($color_name);
        if (isset($colors[$color_name]))
            return $colors[$color_name];
        else
            return false;
    }

function getStorageControllers()
{
    $controllers = array();
    $dir = ROOT.DS.'src'.DS.'storage-controllers';
    if (!is_dir($dir)) return $controllers;
    if ($handle = opendir($dir)) {
        while (false !== ($entry = readdir($handle))) {
            if ($entry != "." && $entry != "..") {
                if(endswith($entry,'.controller.php'))
                {
                    $controllers[] = ucfirst(substr($entry,0,-15)).'Storage';
                    include_once($dir.DS.$entry);
                }
            }
        }
        closedir($handle);
    }

    return $controllers;
}

function loadAllContentControllers($all=false)
{
    static $cache = array();
    $cachekey = $all === true ? 'all' : 'allowed';
    if (isset($cache[$cachekey])) return $cache[$cachekey];

    $allowedcontrollers = false;
    if(defined('CONTENTCONTROLLERS') && CONTENTCONTROLLERS != '' && $all!==true)
    {
        $allowedcontrollers = array_map('strtolower', explode(',',CONTENTCONTROLLERS));
    }
    $controllers = array();
    if ($handle = opendir(ROOT.DS.'src'.DS.'content-controllers')) {
        while (false !== ($entry = readdir($handle))) {
            if ($entry != "." && $entry != "..") {
                if(
                    is_dir(ROOT.DS.'src'.DS.'content-controllers'.DS.$entry) &&
                    file_exists(ROOT.DS.'src'.DS.'content-controllers'.DS.$entry.DS."$entry.controller.php") &&
                    (
                        ($allowedcontrollers!==false && in_array($entry,$allowedcontrollers) )
                        ||
                        $allowedcontrollers===false)
                    )
                {
                    $controllers[] = ucfirst($entry).'Controller';
                    require_once(ROOT.DS.'src'.DS.'content-controllers'.DS.$entry.DS."$entry.controller.php");
                }
            }
        }
        closedir($handle);
    }

    return $cache[$cachekey] = $controllers;
}

function getAllContentFiletypes()
{
    static $types = null;
    if ($types !== null) return $types;

    $types = array();
    $controllers = loadAllContentControllers();
    foreach($controllers as $c)
    {
        $instance = new $c;
        if($instance::ctype=='static')
            $types = array_merge($types,$instance->getRegisteredExtensions());
    }

    return $types;
}

//extensions of controllers that actually accept file uploads (mime-based ones like image/video/text, not virtual types like url/album)
function getUploadFiletypes()
{
    static $types = null;
    if ($types !== null) return $types;

    $types = array();
    foreach(loadAllContentControllers() as $c)
    {
        $instance = new $c;
        if($instance::ctype=='static' && !empty($instance->mimes ?? null))
            $types = array_merge($types,$instance->getRegisteredExtensions());
    }

    return $types = array_values(array_unique($types));
}

//value for <input accept> / Dropzone acceptedFiles: mime types plus dotted extensions.
//mime entries matter because the server accepts by file content, so valid files with odd or missing extensions must not be blocked client-side
function getUploadAcceptString()
{
    static $accept = null;
    if ($accept !== null) return $accept;

    $entries = array();
    foreach(loadAllContentControllers() as $c)
    {
        $instance = new $c;
        if($instance::ctype=='static' && !empty($instance->mimes ?? null))
            $entries = array_merge($entries,$instance->mimes,array_map(fn($e) => '.'.$e, $instance->getRegisteredExtensions()));
    }

    return $accept = implode(',', array_unique($entries));
}

function rrmdir($dir) { 
    chmod($dir, 0777);
    if (is_dir($dir)) { 
      $objects = scandir($dir); 
      foreach ($objects as $object) { 
        if ($object != "." && $object != "..") { 
          if (is_dir($dir."/".$object))
            rrmdir($dir."/".$object);
          else
          {
            unlink($dir."/".$object); 
          }
        } 
      }
      rmdir($dir); 
    } 
  }

function storeFile($srcfile,$hash,$deleteoriginal=false)
{
    if(is_dir(getDataDir().DS.$hash) && file_exists(getDataDir().DS.$hash.DS.$hash)) return;
    mkdir(getDataDir().DS.$hash);
	$file = getDataDir().DS.$hash.DS.$hash;
	
    copy($srcfile, $file);
    if($deleteoriginal===true)
        unlink($srcfile);

    addSha1($hash,sha1_file($file));
       
    if(defined('LOG_UPLOADER') && LOG_UPLOADER)
	{
		$fh = fopen(getDataDir().DS.'uploads.csv', 'a');
		fwrite($fh, time().';;'.$hash.';'.getUserIP()."\n");
		fclose($fh);
	}

    return $file;
}

function getDeleteCodeOfHash($hash)
{
    $metadata = getMetadataOfHash($hash);
    if($metadata && isset($metadata['delete_code']))
        return $metadata['delete_code'];
    else
        return false;
}

// an empty code never matches: hashes without a stored delete_code and an
// unset MASTER_DELETE_CODE (defined as '' by the Docker config) must not be deletable
function isValidDeleteCode($hash, $code)
{
    if(!is_string($code) || $code==='') return false;

    $correctCode = getDeleteCodeOfHash($hash);
    if(is_string($correctCode) && $correctCode!=='' && hash_equals($correctCode,$code))
        return true;

    $masterCode = defined('MASTER_DELETE_CODE') ? (string)MASTER_DELETE_CODE : '';
    if($masterCode!=='' && hash_equals($masterCode,$code))
        return true;

    return false;
}

function getMetadataOfHash($hash)
{
    $metadata = [];
    $metadatafile = getDataDir().DS.$hash.DS.'meta.json';
    if(file_exists($metadatafile))
    {
        $json = file_get_contents($metadatafile);
        $metadata = json_decode($json,true);
    }
    return $metadata;
}

function deleteHash($hash)
{
    //@todo: add hash to deleted list. also on all controllers

    //delete all files in directory
    rrmdir(getDataDir().DS.$hash);

    //tell every storage controller to delete theirs as well
    $sc = getStorageControllers();
    foreach($sc as $contr)
    {
        $c = new $contr();
        if($c->isEnabled()===true && $c->hashExists($hash)) 
        {
            $c->deleteFile($hash);
        }
        //delete encrypted file if it exists
        if($c->isEnabled()===true && defined('ENCRYPTION_KEY') && ENCRYPTION_KEY !='' && $c->hashExists($hash.'.enc'))
        {
            $c->deleteFile($hash.'.enc');
        }
    }
}

/**
 * Check if a given IPv4 or IPv6 is in a network
 * @param  string $ip    IP to check in IPV4 format eg. 127.0.0.1
 * @param  string $range IP/CIDR netmask eg. 127.0.0.0/24, or 2001:db8::8a2e:370:7334/128
 * @return boolean true if the ip is in this range / false if not.
 * via https://stackoverflow.com/a/56050595/1174516
 */
function isIPInRange( $ip, $range ) {

    if(strpos($range,',')!==false)
    {
        // we got a list of ranges. splitting
        $ranges = array_map('trim',explode(',',$range));
        foreach($ranges as $range)
            if(isIPInRange($ip,$range)) return true;
        return false;
    }
    // Get mask bits
    list($net, $maskBits) = explode('/', $range);

    // Size
    $size = (strpos($ip, ':') === false) ? 4 : 16;

    // Convert to binary
    $ip = inet_pton($ip);
    $net = inet_pton($net);
    if (!$ip || !$net) {
        throw new InvalidArgumentException('Invalid IP address');
    }

    // Build mask
    $solid = floor($maskBits / 8);
    $solidBits = $solid * 8;
    $mask = str_repeat(chr(255), $solid);
    for ($i = $solidBits; $i < $maskBits; $i += 8) {
        $bits = max(0, min(8, $maskBits - $i));
        $mask .= chr((pow(2, $bits) - 1) << (8 - $bits));
    }
    $mask = str_pad($mask, $size, chr(0));

    // Compare the mask
    return ($ip & $mask) === ($net & $mask);
}

function loadContentControllers()
{
    if(defined('CONTENTCONTROLLERS') && CONTENTCONTROLLERS != '')
    {
        $controllers = explode(',',CONTENTCONTROLLERS);
        foreach($controllers as $controller)
        {
            $controller = strtolower($controller);
            if(@file_exists(ROOT . DS . 'content-controllers' . DS. $controller. DS . $controller.'.controller.php'))
                require_once(ROOT . DS . 'content-controllers' . DS. $controller. DS . $controller.'.controller.php');
        }
    }
    else
        loadAllContentControllers();
}

function ip_in_range($ip, $range) {
    if (strpos($range, '/') == false)
        $range .= '/32';

    // $range is in IP/CIDR format eg 127.0.0.1/24
    list($range, $netmask) = explode('/', $range, 2);
    $range_decimal = ip2long($range);
    $ip_decimal = ip2long($ip);
    $wildcard_decimal = pow(2, (32 - $netmask)) - 1;
    $netmask_decimal = ~ $wildcard_decimal;
    return (($ip_decimal & $netmask_decimal) == ($range_decimal & $netmask_decimal));
}


// from https://www.cloudflare.com/ips-v4
// and  https://www.cloudflare.com/ips-v6
function _cloudflare_CheckIP($ip) {
    $cf_ips = array_filter(array_map('trim',explode("\n","
    173.245.48.0/20
    103.21.244.0/22
    103.22.200.0/22
    103.31.4.0/22
    141.101.64.0/18
    108.162.192.0/18
    190.93.240.0/20
    188.114.96.0/20
    197.234.240.0/22
    198.41.128.0/17
    162.158.0.0/15
    104.16.0.0/13
    104.24.0.0/14
    172.64.0.0/13
    131.0.72.0/22
    2400:cb00::/32
    2606:4700::/32
    2803:f800::/32
    2405:b500::/32
    2405:8100::/32
    2a06:98c0::/29
    2c0f:f248::/32
    ")));

    // ipMatchesList() and not ip_in_range(): the latter is IPv4-only and
    // treats every IPv6 address as a match for the IPv6 ranges above
    return ipMatchesList($ip, implode(',', $cf_ips));
}

function _cloudflare_Requests_Check($server = null) {
    if($server === null) $server = $_SERVER;
    $flag = true;

    if(!isset($server['HTTP_CF_CONNECTING_IP']))   $flag = false;
    if(!isset($server['HTTP_CF_IPCOUNTRY']))       $flag = false;
    if(!isset($server['HTTP_CF_RAY']))             $flag = false;
    if(!isset($server['HTTP_CF_VISITOR']))         $flag = false;
    return $flag;
}

function isCloudflare() {
    $ipCheck        = _cloudflare_CheckIP($_SERVER['REMOTE_ADDR']);
    $requestCheck   = _cloudflare_Requests_Check();
    return ($ipCheck && $requestCheck);
}

function executeUploadPermission()
{
    if(defined('ALLOWED_SUBNET') && !isIPAllowedBySubnet(getUserIP(), ALLOWED_SUBNET))
    {
        http_response_code(403);
        exit(json_encode(array('status'=>'err','reason'=> 'Access denied')));
    }
    else if(defined('UPLOAD_CODE') && UPLOAD_CODE!='')
    {
        if(!isset($_REQUEST['uploadcode']) || $_REQUEST['uploadcode']!=UPLOAD_CODE)
        {
            http_response_code(403);
            exit(json_encode(array('status'=>'err','reason'=> 'Incorrect upload code specified - Access denied')));
        }
    }
}

/**
 * Checks if a URL is valid
 * @param string $url
 * @return boolean (true if valid, false if not)
 */
function checkURLForPrivateIPRange($url)
{
    $host = getHost($url);
    $ip = gethostbyname($host);
    if(is_public_ipv4($ip) || is_public_ipv6($ip)) return false;
    return true;
}

/**
 * Safely fetches a remote URL for the "upload from URL" feature.
 *
 * Resolves the hostname exactly once per hop and connects directly to
 * that resolved IP (with the original Host header / TLS SNI preserved).
 * This closes the DNS-rebinding TOCTOU window that exists when a
 * private-IP check and the actual fetch perform independent DNS
 * lookups: an attacker's DNS could answer public for the check and
 * internal for the fetch. Also enforces $maxBytes while streaming,
 * so no separate (and equally rebindable) size-probe request is needed.
 *
 * Redirects are not auto-followed by the stream itself (that would let
 * a redirect target a private IP) — instead each hop's target is
 * re-validated through the same public-IP pinning as the original URL,
 * up to $maxRedirects times, so real CDN redirects work without
 * reopening the SSRF hole.
 *
 * @return array{ok:bool,error:?string,body:?string}
 */
function fetchPublicUrl($url, $maxBytes = 20971520, $maxRedirects = 5)
{
    for($hop = 0; $hop <= $maxRedirects; $hop++)
    {
        $result = fetchPublicUrlSingleHop($url, $maxBytes);
        if(!$result['ok'] || $result['location'] === null)
            return array('ok'=>$result['ok'], 'error'=>$result['error'], 'body'=>$result['body']);

        $url = $result['location'];
    }

    return array('ok'=>false, 'error'=>'Too many redirects', 'body'=>null);
}

/**
 * @return array{ok:bool,error:?string,body:?string,location:?string}
 */
function fetchPublicUrlSingleHop($url, $maxBytes)
{
    $parts = parse_url(trim($url));
    if(!$parts || empty($parts['host']) || empty($parts['scheme']) || !in_array(strtolower($parts['scheme']), array('http','https')))
        return array('ok'=>false, 'error'=>'Invalid URL', 'body'=>null, 'location'=>null);

    $host = $parts['host'];
    $ip = gethostbyname($host);
    if(!is_public_ipv4($ip) && !is_public_ipv6($ip))
        return array('ok'=>false, 'error'=>'Private IP range', 'body'=>null, 'location'=>null);

    $scheme = strtolower($parts['scheme']);
    $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
    $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    $ipForUrl = strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip;
    $pinnedUrl = $scheme . '://' . $ipForUrl . ':' . $port . $path;

    $context = stream_context_create(array(
        'http' => array(
            'header' => "Host: $host\r\n",
            'follow_location' => 0,
            'timeout' => 15,
        ),
        'ssl' => array(
            'peer_name' => $host,
            'SNI_enabled' => true,
            'verify_peer' => true,
            'verify_peer_name' => true,
        ),
    ));

    $fp = @fopen($pinnedUrl, 'rb', false, $context);
    if(!$fp)
        return array('ok'=>false, 'error'=>'Could not fetch URL', 'body'=>null, 'location'=>null);

    $statusCode = null;
    $location = null;
    foreach($http_response_header ?? array() as $headerLine)
    {
        if(preg_match('#^HTTP/\S+\s+(\d{3})#', $headerLine, $m))
            $statusCode = (int)$m[1];
        else if(stripos($headerLine, 'Location:') === 0)
            $location = trim(substr($headerLine, 9));
    }

    if(in_array($statusCode, array(301, 302, 303, 307, 308), true) && $location)
    {
        fclose($fp);
        $resolvedLocation = resolveUrl($url, $location);
        if(!$resolvedLocation)
            return array('ok'=>false, 'error'=>'Invalid redirect URL', 'body'=>null, 'location'=>null);
        return array('ok'=>true, 'error'=>null, 'body'=>null, 'location'=>$resolvedLocation);
    }

    $body = '';
    while(!feof($fp))
    {
        $chunk = fread($fp, 8192);
        if($chunk === false) break;
        $body .= $chunk;
        if(strlen($body) > $maxBytes)
        {
            fclose($fp);
            return array('ok'=>false, 'error'=>'File too big. 20MB max', 'body'=>null, 'location'=>null);
        }
    }
    fclose($fp);

    return array('ok'=>true, 'error'=>null, 'body'=>$body, 'location'=>null);
}

/**
 * Resolves a (possibly relative) redirect target against the URL it came from.
 */
function resolveUrl($baseUrl, $location)
{
    if(parse_url($location, PHP_URL_SCHEME))
        return $location;

    $base = parse_url($baseUrl);
    if(!$base || empty($base['host']))
        return false;

    $scheme = $base['scheme'] ?? 'http';
    $port = isset($base['port']) ? ':' . $base['port'] : '';
    $authority = $scheme . '://' . $base['host'] . $port;

    if(strpos($location, '//') === 0)
        return $scheme . ':' . $location;
    if(strpos($location, '/') === 0)
        return $authority . $location;

    $basePath = isset($base['path']) ? preg_replace('#/[^/]*$#', '/', $base['path']) : '/';
    return $authority . $basePath . $location;
}

function getHost($url){ 
    $URIs = parse_url(trim($url)); 
    $host = !empty($URIs['host'])? $URIs['host'] : explode('/', $URIs['path'])[0];
    return $host;  
} 

/**
 * IPv4 blocks that are not globally reachable (IANA IPv4 Special-Purpose
 * Address Registry, plus multicast). The "upload from URL" fetch must never
 * connect to any of them.
 *
 * This is an explicit list on purpose: PHP's FILTER_FLAG_NO_PRIV_RANGE |
 * FILTER_FLAG_NO_RES_RANGE only covers RFC 1918, loopback, link-local,
 * 0.0.0.0/8 and 240.0.0.0/4 - it lets through 100.64.0.0/10 (CGNAT, also what
 * Tailscale and some cloud-internal services use), 198.18.0.0/15 and others
 * (GHSA-qgq8-pjrm-q3fg).
 */
function nonPublicIPv4Ranges()
{
    return array(
        '0.0.0.0/8',        // "this network" (RFC 791)
        '10.0.0.0/8',       // private (RFC 1918)
        '100.64.0.0/10',    // shared address space / CGNAT (RFC 6598)
        '127.0.0.0/8',      // loopback
        '169.254.0.0/16',   // link-local, cloud metadata services
        '172.16.0.0/12',    // private (RFC 1918)
        '192.0.0.0/24',     // IETF protocol assignments (RFC 6890)
        '192.0.2.0/24',     // documentation TEST-NET-1 (RFC 5737)
        '192.88.99.0/24',   // deprecated 6to4 relay anycast (RFC 7526)
        '192.168.0.0/16',   // private (RFC 1918)
        '198.18.0.0/15',    // benchmarking (RFC 2544)
        '198.51.100.0/24',  // documentation TEST-NET-2 (RFC 5737)
        '203.0.113.0/24',   // documentation TEST-NET-3 (RFC 5737)
        '224.0.0.0/4',      // multicast
        '240.0.0.0/4',      // reserved, incl. limited broadcast
    );
}

/**
 * Blocks inside the IPv6 global unicast space (2000::/3) that are not
 * globally reachable or that tunnel to an embedded IPv4 address. Everything
 * outside 2000::/3 (loopback, IPv4-mapped, NAT64, ULA, link-local,
 * multicast, ...) is rejected by is_public_ipv6() without needing a list.
 */
function nonPublicIPv6Ranges()
{
    return array(
        '2001::/23',        // IETF protocol assignments, incl. Teredo, ORCHID, benchmarking
        '2001:db8::/32',    // documentation (RFC 3849)
        '2002::/16',        // 6to4 - embeds an arbitrary IPv4 address (RFC 3056)
        '3fff::/20',        // documentation (RFC 9637)
    );
}

function is_public_ipv4($ip=NULL)
{
    if(!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== $ip)
        return FALSE;

    foreach(nonPublicIPv4Ranges() as $range)
        if(isIPInRange($ip, $range)) return FALSE;

    return TRUE;
}

function is_public_ipv6($ip=NULL)
{
    if(!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== $ip)
        return FALSE;

    // only global unicast can be public at all
    if(!isIPInRange($ip, '2000::/3'))
        return FALSE;

    foreach(nonPublicIPv6Ranges() as $range)
        if(isIPInRange($ip, $range)) return FALSE;

    return TRUE;
}

function assetUrl($path)
{
    $file = ROOT . DS . 'web' . $path;
    $v = @filemtime($file);
    return $path . ($v ? '?v=' . $v : '');
}

function getDataDir()
{
    if (defined('_TEST_DATA_OVERRIDE')) return _TEST_DATA_OVERRIDE;  // test isolation
    if(defined('SPLIT_DATA_DIR') && SPLIT_DATA_DIR===true && getDomain() && in_array(getDomain(),explode(',',ALLOWED_DOMAINS)))
    {
        $dir = ROOT.DS.'data'.DS.getDomain();
        if(!is_dir($dir)) mkdir($dir);
        return $dir;
    }
    return ROOT.DS.'data';
}

function getDomain($stripport=true)
{
    $host = $_SERVER['HTTP_HOST'];
    //strip port
    if(strpos($host,':')!==false)
        $strippedhost = substr($host,0,strpos($host,':'));
    else $strippedhost = $host;

    //check if it's in ALLOWED_DOMAINS
    if(defined('ALLOWED_DOMAINS') && ALLOWED_DOMAINS!='')
    {
        $domains = explode(',',ALLOWED_DOMAINS);
        if(!in_array($strippedhost,$domains)) //always check without port
            return false;
        else return ($stripport ? $strippedhost : $host);
    }
    else if(!defined('ALLOWED_DOMAINS')){
        //if not defined, we can use any domain
        return ($stripport ? $strippedhost : $host);
    }
    else return false;
}

function getURL()
{
    if(defined('URL') && URL !='')
        return URL;
    $protocol = strpos(strtolower($_SERVER['SERVER_PROTOCOL']), 'https') === FALSE ? 'http' : 'https';
    return $protocol . '://' . getDomain(false).'/';
}

const VIEW_LASTACCESSED_PREFIX = 'lastaccessed:';

function recordView($hash)
{
    if (!isset($GLOBALS['redis']) || !$GLOBALS['redis']) return;
    $GLOBALS['redis']->incr("served:$hash");
    $GLOBALS['redis']->set(VIEW_LASTACCESSED_PREFIX.$hash, time());
}

function redisScanKeys(string $pattern): array
{
    if (!isset($GLOBALS['redis']) || !$GLOBALS['redis']) return [];
    $keys = [];
    $it = null;
    while (($batch = $GLOBALS['redis']->scan($it, $pattern)) !== false) {
        $keys = array_merge($keys, $batch);
    }
    return $keys;
}

function flushViews(): array
{
    $result = ['flushed' => [], 'skipped' => []];
    if (!isset($GLOBALS['redis']) || !$GLOBALS['redis']) return $result;

    foreach (redisScanKeys(VIEW_LASTACCESSED_PREFIX.'*') as $key) {
        $hash = substr($key, strlen(VIEW_LASTACCESSED_PREFIX));

        // Defense in depth: isExistingHash() is just is_dir(), so a hash of
        // '.' or '..' would otherwise pass it and let updateMetaData() write
        // outside the intended hash directory. basename() alone doesn't catch
        // '.'/'..' since basename() of either returns itself unchanged.
        if ($hash === '' || $hash === '.' || $hash === '..' || basename($hash) !== $hash) {
            addToLog("flushViews: skipping suspicious key $key");
            $result['skipped'][] = $hash;
            continue;
        }

        if (!isExistingHash($hash)) {
            addToLog("flushViews: skipping $hash, hash directory no longer exists");
            $result['skipped'][] = $hash;
            continue;
        }

        try {
            $ts = (int)$GLOBALS['redis']->get($key);
            $views = (int)$GLOBALS['redis']->get("served:$hash");
            updateMetaData($hash, ['last_accessed' => $ts, 'views' => $views]);
            $GLOBALS['redis']->del($key);
            $result['flushed'][] = $hash;
        } catch (\Throwable $e) {
            addToLog("flushViews: $hash failed: " . $e->getMessage());
            $result['skipped'][] = $hash;
        }
    }

    return $result;
}

function connectRedis(): void
{
    if (!defined('REDIS_CACHING') || REDIS_CACHING == true)
    {
        $server = (!defined('REDIS_SERVER')) ? 'localhost' : REDIS_SERVER;
        // A unix socket path (bare "/..." or "unix://...") combined with a
        // nonzero port makes phpredis resolve the path as a TCP hostname
        // instead of treating it as a socket, throwing a RedisException
        // ("getaddrinfo ... failed"). Port must be 0 for a socket address.
        $isSocket = str_starts_with($server, '/') || str_starts_with($server, 'unix://');
        $port = $isSocket ? 0 : ((!defined('REDIS_PORT')) ? 6379 : REDIS_PORT);
        $GLOBALS['redis'] = openRedisConnection($server, $port);
    }
}

/**
 * Connects to Redis or returns null. Redis is only a cache, so a server that
 * is down must not take every request with it: the connect is limited to
 * $timeout seconds and failures are logged, after which the app runs uncached
 * (all callers check for an unset/empty $GLOBALS['redis']).
 */
function openRedisConnection($server, $port, $timeout = 1.0)
{
    try {
        $redis = new Redis();
        if(@$redis->connect($server, $port, $timeout))
            return $redis;
        error_log("Could not connect to Redis at $server");
    } catch (\Throwable $e) {
        error_log("Could not connect to Redis at $server: ".$e->getMessage());
    }
    return null;
}

function updateMetaData($hash, $meta)
{
    $metaFile = getDataDir() . DS . $hash . DS . 'meta.json';
    if (file_exists($metaFile)) {
        $currentMeta = json_decode(file_get_contents($metaFile), true);
        if (!is_array($currentMeta)) $currentMeta = [];
        $newMeta = array_merge($currentMeta, $meta);
        file_put_contents($metaFile, json_encode($newMeta));
    } else {
        file_put_contents($metaFile, json_encode($meta));
    }
}

function addToLog($data,$logfile=ROOT.DS.'logs/app.log')
{
    $fp = fopen($logfile,'a');
    fwrite($fp,date("d.m.y H:i")."\t[".getURL()."] | ".$data."\n");
    fclose($fp);
}

function isCacheStale(): bool
{
    if (!isset($GLOBALS['redis']) || !$GLOBALS['redis']) return true;
    $builtAt = $GLOBALS['redis']->get('stats:built_at');
    if (!$builtAt) return true;
    return (time() - (int)$builtAt) > 1800;
}

function rebuildStatsCache(): void
{
    if (!isset($GLOBALS['redis']) || !$GLOBALS['redis']) return;

    $dirs = glob(getDataDir().DS.'*', GLOB_ONLYDIR);
    if (empty($dirs)) {
        $GLOBALS['redis']->del('stats:index');
        $GLOBALS['redis']->set('stats:built_at', (string)time());
        return;
    }

    $hashes = array_map('basename', $dirs);

    // Batch-fetch all view counts in one MGET instead of N individual GETs
    $viewKeys = array_map(fn($h) => 'served:'.$h, $hashes);
    $viewValues = $GLOBALS['redis']->mget($viewKeys);
    $views = array_combine($hashes, $viewValues);

    // Write all entries through a pipeline to minimize round-trips
    $GLOBALS['redis']->del('stats:index');
    $pipe = $GLOBALS['redis']->multi(Redis::PIPELINE);
    foreach ($dirs as $dir) {
        $hash = basename($dir);
        $meta = getMetadataOfHash($hash);
        $file = $dir.DS.$hash;
        $pipe->hset('stats:index', $hash, json_encode([
            'hash'              => $hash,
            'views'             => (int)($views[$hash] ?? 0),
            'mime'              => $meta['mime'] ?? '',
            'ip'                => $meta['ip'] ?? '',
            'uploaded'          => $meta['uploaded'] ?? 0,
            'original_filename' => $meta['original_filename'] ?? '',
            'size'              => file_exists($file) ? filesize($file) : 0,
        ]));
    }
    $pipe->exec();

    $GLOBALS['redis']->set('stats:built_at', (string)time());
}

function getStatsPage(int $page, string $sort, string $dir, string $q): array
{
    $allowedSorts = ['views', 'uploaded', 'mime', 'size', 'hash', 'original_filename', 'ip'];
    if (!in_array($sort, $allowedSorts, true)) $sort = 'uploaded';
    if (!in_array($dir, ['asc', 'desc'], true)) $dir = 'desc';
    $page = max(1, $page);

    $rows = [];
    if (isset($GLOBALS['redis']) && $GLOBALS['redis']) {
        $raw = $GLOBALS['redis']->hgetall('stats:index');
        foreach ($raw as $hash => $json) {
            $entry = json_decode($json, true);
            if (!$entry) continue;
            $entry['hash'] = $hash;
            $rows[] = $entry;
        }
    }

    // Filter
    if ($q !== '') {
        $q = strtolower($q);
        $rows = array_values(array_filter($rows, function($r) use ($q) {
            return str_contains(strtolower($r['hash'] ?? ''), $q)
                || str_contains(strtolower($r['original_filename'] ?? ''), $q)
                || str_contains(strtolower($r['ip'] ?? ''), $q)
                || str_contains(strtolower($r['mime'] ?? ''), $q);
        }));
    }

    // Sort
    usort($rows, function($a, $b) use ($sort, $dir) {
        $av = $a[$sort] ?? 0;
        $bv = $b[$sort] ?? 0;
        $cmp = is_numeric($av) && is_numeric($bv)
            ? ($av <=> $bv)
            : strcmp((string)$av, (string)$bv);
        return $dir === 'asc' ? $cmp : -$cmp;
    });

    $total = count($rows);
    $pageSize = 50;
    $totalPages = $total > 0 ? (int)ceil($total / $pageSize) : 0;
    $page = min($page, max(1, $totalPages));
    $rows = array_slice($rows, ($page - 1) * $pageSize, $pageSize);

    return [
        'rows'        => $rows,
        'total'       => $total,
        'page'        => $page,
        'total_pages' => $totalPages,
        'sort'        => $sort,
        'dir'         => $dir,
        'q'           => $q,
    ];
}

function getLogs($type='app',$filter=false)
{
    $logs = array();
    $logfile = ROOT.DS.'logs/'.$type.'.log';
    if($type && file_exists($logfile))
    {
        $handle = fopen($logfile, "r");
        if ($handle) {
            while (($line = fgets($handle)) !== false) {
                if($filter && strpos($line,$filter)===false) continue;
                $logs[] = $line;
            }
            fclose($handle);
        }
    }
    return $logs;
}

function getAllHashes()
{
    $hashes = [];
    foreach (glob(getDataDir().DS.'*') as $dir) {
        if (is_dir($dir) && file_exists($dir.DS.basename($dir))) {
            $hashes[] = basename($dir);
        }
    }
    return $hashes;
}

function rebuildMeta(){
    $hashes = getAllHashes();
    $o = '';

    foreach($hashes as $h){
        $o.= "[i] $h\n";
        $metaFile = getDataDir() . DS . $h . DS . 'meta.json';
        $metadata = [];
        if (file_exists($metaFile)) {
            $metadata = json_decode(file_get_contents($metaFile), true);
        }

        if(!$metadata['mime'])
        {
            $metadata['mime'] = getFileMimeType(getDataDir() . DS . $h . DS . $h);
            $o.= "  [+] Added MIME type: ".$metadata['mime']."\n";
        }
        if(!$metadata['size'])
        {
            $metadata['size'] = filesize(getDataDir() . DS . $h . DS . $h);
            $metadata['size_human'] = renderSize($metadata['size']);

            $o.= "  [+] Added size: ".$metadata['size']." (".$metadata['size_human'].")\n";
        }
        if(!$metadata['uploaded'])
        {
            $metadata['uploaded'] = filectime(getDataDir() . DS . $h . DS . $h);
            $o.= "  [+] Restored creation time from file parameter: ".$metadata['uploaded']." -> ".date('d.m.y H:i',$metadata['uploaded'])."\n";
        }
        if(!$metadata['hash'])
        {
            $metadata['hash'] = $h;
            $o.= "  [+] Added hash\n";
        }
        if(!$metadata['delete_code'])
        {
            if(file_exists(getDataDir() . DS . $h . DS . 'deletecode'))
            {
                $metadata['delete_code'] = file_get_contents(getDataDir() . DS . $h . DS . 'deletecode');
                unlink(getDataDir() . DS . $h . DS . 'deletecode');
                $metadata['delete_url'] = getURL().'delete_'.$metadata['delete_code'].'/'.$h;
                $o.= "  [+] Imported old style delete code and updated delete_url to ".$metadata['delete_url']."\n";
            }
            else{
                $metadata['delete_code'] = getRandomString(32);
                $metadata['delete_url'] = getURL().'delete_'.$metadata['delete_code'].'/'.$h;
                $o.= "  [+] Created new delete code and updated delete_url to ".$metadata['delete_url']."\n";
            }
        }
        if(!$metadata['ip'])
        {
            if(file_exists(getDataDir() . DS . 'uploads.csv'))
            {
                $handle = fopen(getDataDir() . DS . 'uploads.csv', "r");
                if ($handle) {
                    while (($line = fgets($handle)) !== false) {
                        if(strpos($line,$h)===false) continue;
                        $a = explode(';',$line);
                        $time = $a[0];
                        $hash = $a[2];
                        $ip = $a[3];
                        if($hash!=$h) continue;
                        $metadata['ip'] = $ip;
                        $metadata['uploaded'] = $time;
                        $o.= "  [+] Found uploader ip in uploads.csv: ".$ip."\tupload time: ".date('d.m.y H:i',$time)."\n";
                        break;
                    }
                    fclose($handle);
                }
            }
        }

        file_put_contents($metaFile, json_encode($metadata));
    }

    return $o;
}

function getFileMimeType($file)
{
    // "new finfo" on a missing extension is an Error, not an Exception, so the
    // old catch(Exception) fallback never ran - go through the shared helper
    $type = detectMimeWithCharset($file);
    if(!$type) return false;
    return trim(explode(';', $type)[0]);
}

function getRelativeToDataPath(string $path): string
{
    // Resolve real paths
    $realBase = realpath(ROOT.DS.'data');
    $realPath = realpath($path);

    if ($realBase === false || $realPath === false) {
        throw new InvalidArgumentException("Invalid path or base directory: $path, ".ROOT.DS.'data');
    }

    $baseParts = explode(DIRECTORY_SEPARATOR, trim($realBase, DIRECTORY_SEPARATOR));
    $pathParts = explode(DIRECTORY_SEPARATOR, trim($realPath, DIRECTORY_SEPARATOR));

    // Find common path length
    $i = 0;
    while (isset($baseParts[$i], $pathParts[$i]) && $baseParts[$i] === $pathParts[$i]) {
        $i++;
    }

    // How many directories to go up from base
    $upDirs = count($baseParts) - $i;
    $relativeParts = array_merge(array_fill(0, $upDirs, '..'), array_slice($pathParts, $i));

    return implode('/', $relativeParts);
}

function serveFile($path){
    try {
        $relativePath = getRelativeToDataPath($path);
        //since x-accel-redirect does not support paths outside its root, we need to check if the path is relative or absolute
        if(startsWith($relativePath,'..'))
            readfile($path);
        else
            header('X-Accel-Redirect: '. $relativePath);
    } catch (InvalidArgumentException) {
        // realpath() failed (file may not exist or path is unresolvable); serve directly
        readfile($path);
    }
}

function getReports(){
    $reports = [];
    $reportFile = getDataDir().DS.'reports.json';
    if(file_exists($reportFile)){
        $reports = json_decode(file_get_contents($reportFile), true);
    }
    return $reports;
}

function addReport($hashes, $note){
    if(!$hashes || count($hashes)===0){
        return false;
    }
    $reports = getReports();
    $report['id'] = uniqid();
    $report['timestamp'] = time();
    $report['hashes'] = is_array($hashes) ? $hashes : [$hashes];
    $report['note'] = $note;
    $report['status'] = 'open';
    $report['ip'] = getUserIP();
    $reports[] = $report;
    file_put_contents(getDataDir().DS.'reports.json', json_encode($reports, JSON_PRETTY_PRINT));
    return $report['id'];
}