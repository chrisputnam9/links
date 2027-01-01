<?php

require_once(DIR_COM . DS . 'class_cloudflare.php');
require_once(DIR_COM . DS . 'db.php');

class Link
{
    const URL_INDEX_LENGTH=255;

    // Valid Route Methods
    static $route_methods=[
        'iframe',
        'multilink',
        'redirect',
        'reserved',
        'serve',
        'text',
    ];

    protected $id=null;
    protected $url_index=null;

    public $url_full=null;
    public $slug=null;
    public $short_url=null;
    public $description=null;
    public $type='redirect';

    static function route()
    {

        // Get URL
        $url = empty($_SERVER['REQUEST_URI']) ? "" : $_SERVER['REQUEST_URI'];
        // Parse out slug
        $slug = self::clean_slug($url);

        if (!empty($slug))
        {
            $db = _db();

            // Query for slug
            $stmt = $db->prepare("SELECT * FROM link WHERE slug=?");
            $stmt->execute([$slug]);

            // Should only be one match, but we'll loop to be flexible
            $matches=$stmt->fetchAll(PDO::FETCH_CLASS, 'Link');
            foreach ($matches as $link)
            {
                $method = [$link, $link->type];
                if (in_array($link->type, $link::$route_methods) and is_callable($method))
                {
                    // If this succeeds, it should call shutdown
                    call_user_func($method);
                }
            }
        }

        // At this point, no valid match has been found, resort to 404
        throw new Exception('Invalid link - 404');
    }

    // Clean a potential slug
    static function clean_slug($slug)
    {
        if (!is_string($slug) || $slug === '')
        {
            return '';
        }

        // Strip query string and fragment before trimming slashes
        $slug = explode('?', $slug, 2)[0];
        $slug = explode('#', $slug, 2)[0];

        return trim($slug, '/');
    }

    // Validate that a redirect target uses http/https and has no control chars
    static function is_safe_redirect_url($url)
    {
        if (!is_string($url) || $url === '')
        {
            return false;
        }

        // Reject CR/LF and other ASCII control characters (header injection)
        if (preg_match('/[\x00-\x1F\x7F]/', $url))
        {
            return false;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false)
        {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts))
        {
            return false;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';

        return in_array($scheme, ['http', 'https'], true) && $host !== '';
    }

    // Resolve and validate a local file path inside the public directory
    static function resolve_serve_path($relative_path, $pub_root = null)
    {
        if (!is_string($relative_path) || $relative_path === '' || strpos($relative_path, "\0") !== false)
        {
            return null;
        }

        $normalized = ltrim(str_replace('\\', '/', $relative_path), '/');
        if ($normalized === '')
        {
            return null;
        }

        foreach (explode('/', $normalized) as $segment)
        {
            if ($segment === '' || $segment === '.' || $segment === '..' || $segment[0] === '.')
            {
                return null;
            }
        }

        $ext = strtolower(pathinfo($normalized, PATHINFO_EXTENSION));
        if (in_array($ext, ['php', 'phtml', 'phar'], true))
        {
            return null;
        }

        $root = $pub_root ?? DIR_PUB;
        $real_pub = realpath($root);
        if ($real_pub === false)
        {
            return null;
        }

        $real_file = realpath($real_pub . DS . str_replace('/', DS, $normalized));
        if ($real_file === false)
        {
            return null;
        }

        $prefix = rtrim($real_pub, DS) . DS;
        if (!str_starts_with($real_file, $prefix))
        {
            return null;
        }

        if (!is_file($real_file) || !is_readable($real_file))
        {
            return null;
        }

        return $real_file;
    }

    // Check if a detected MIME type matches configured allowlist patterns
    static function is_acceptable_mime($mime, $patterns = null)
    {
        if (!is_string($mime) || $mime === '')
        {
            return false;
        }

        $mime = strtolower($mime);
        $patterns = $patterns ?? Config::$acceptable_mime_patterns;

        foreach ($patterns as $_pattern)
        {
            if (preg_match('~^' . $_pattern . '$~i', $mime))
            {
                return true;
            }
        }

        return false;
    }

    function shorten()
    {
        if (empty($this->type))
        {
            $this->type = 'redirect';
        }

        if (!in_array($this->type, self::$route_methods, true))
        {
            throw new InvalidArgumentException('Invalid link type');
        }

        if (!is_string($this->url_full) || trim($this->url_full) === '')
        {
            throw new InvalidArgumentException('Link content or URL cannot be empty');
        }

        if ($this->type === 'redirect' && !self::is_safe_redirect_url($this->url_full))
        {
            throw new InvalidArgumentException('Redirect URL must be a valid http or https URL');
        }

        if ($this->type === 'serve')
        {
            if (strpos($this->url_full, "\0") !== false || preg_match('~(^|[/\\\\])\.\.([/\\\\]|$)~', $this->url_full))
            {
                throw new InvalidArgumentException('Invalid serve file path');
            }
        }

        $url_index = $this->get_url_index();
        $db = _db();

        // See if this is already a short URL - don't re-shorten!
        if (
            $this->type === 'redirect'
            && !empty(Config::$url)
            && stripos($this->url_full, Config::$url) === 0
        ) {
            // Parse out slug
            $_url = str_replace(Config::$url, '', $this->url_full);
            $slug = self::clean_slug($_url);

            // Check for link entry with the slug
            $stmt = $db->prepare("SELECT * FROM link WHERE slug=?");
            $stmt->execute([$slug]);
            $duplicates=$stmt->fetchAll(PDO::FETCH_CLASS, 'Link');
            foreach ($duplicates as $duplicate)
            {
                return $duplicate;
            }
        }

        // Check if any existing URL with this index
        $stmt = $db->prepare("SELECT * FROM link WHERE url_index=?");
        $stmt->execute([$url_index]);
        $duplicates=$stmt->fetchAll(PDO::FETCH_CLASS, 'Link');

        foreach ($duplicates as $duplicate)
        {
            // Confirm if full match - matching url_full and type
            if (
                $duplicate->url_full == $this->url_full
                and $duplicate->type == $this->type
                and !empty($duplicate->slug) // Somehow some keep failing every once in a while
            ){
                // Return existing rather than create new
                return $duplicate;
            }
        }

        // If not exists:
        
        //  - insert
        $stmt = $db->prepare('INSERT INTO link (url_full, url_index, description, type) VALUES (?,?,?,?)');
        $stmt->execute([$this->url_full, $url_index, $this->description, $this->type]);

        //  - get auto_increment
        $this->id = $db->lastInsertId();

        //  - generate next slug
        $this->set_slug();

        //  - update inserted row
        $stmt = $db->prepare('UPDATE link SET slug=? WHERE id=?');
        $stmt->execute([$this->slug, $this->id]);

        // Clear CF cache for this URL (would have 404-d before, could have been cached as such)
        if (Cloudflare::is_configured() && !empty(Config::$url))
        {
            $_url = Config::$url . '/' . $this->slug;
            _log('Clearing CF cache for ' . $_url);

            $cf = Cloudflare::instance();
            $result = $cf->run('purge_cache', [ 'files' => [ $_url ] ]);
            _log($result);
        }

        //  - return inserted data
        return $this;
    }

    function get_url_index()
    {
        if (is_null($this->url_index))
        {
            if (empty($this->url_full))
            {
                throw new Exception('Need to set url_full before we can determine url_index value');
            }

            $index = substr($this->url_full, 0, self::URL_INDEX_LENGTH);
            $index = strtolower($index);
            $index = preg_replace('/[^a-z0-9\/\-_\?\&]/', '', $index);
            $this->url_index = $index;
        }
        return $this->url_index;
    }

    function set_slug()
    {
        if (!is_string(Config::$base_digits) || Config::$base_digits === '')
        {
            throw new RuntimeException('Config::$base_digits must be configured');
        }

        $slug = '';

        $base = strlen(Config::$base_digits);
        $remaining = (int) $this->id;

        do {
            $mod = $remaining % $base;
            $digit = Config::$base_digits[$mod];
            $slug = $digit . $slug;
            $remaining = intdiv($remaining - $mod, $base);
        } while ($remaining > 0);

        $this->slug = $slug;
    }

    /**
     * Route Methods
     */

    // Show nice iframe of URL, with information inline
    function iframe ()
    {
        // TODO Not yet implemented
    }

    // Show multiple links
    function multilink ()
    {
        // TODO Not yet implemented
    }

    // Redirect (302) to link
    function redirect ()
    {
        if (!self::is_safe_redirect_url($this->url_full))
        {
            throw new Exception('Invalid redirect URL');
        }

        header('Location: ' . $this->url_full, true, Config::$redirect_code);
        _shutdown();
    }

    // Reserved shortlink - will just 404
    function reserved ()
    {
        return false;
    }

    // Serve raw text snippet safely
    function text ()
    {
        header('Content-Type: text/plain; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        echo (string) $this->url_full;
        _shutdown();
    }

    // Serve local file if valid type
    function serve ()
    {
        // Resolve and confirm file is strictly within DIR_PUB and readable
        $filepath = self::resolve_serve_path($this->url_full, DIR_PUB);
        if ($filepath === null)
        {
            http_response_code(404);
            die("Well, this is strange - it seems like that file used to exist, but now it's gone for some reason... sorry about that!");
        }

        // Get mime type
        $mime = mime_content_type($filepath);
        $mime = is_string($mime) ? strtolower($mime) : '';
        // Confirm acceptable mime type via config
        if (!self::is_acceptable_mime($mime))
        {
            http_response_code(403);
            die("This file type is not allowed - please ask the person who sent you this link to fix the issue");
        }

        // Get additional info for headers
        // TODO set last modified and status code
        $filesize = filesize($filepath);
        
        // Set Headers
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . $filesize);
        
        // Read file to output
        readfile($filepath);

        // Shutdown - end of response
        _shutdown();
    }
}
