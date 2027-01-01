<?php

require_once(DIR_COM . DS . 'class_link.php');

$action = empty($_POST['action']) ? null : $_POST['action'];
$type = empty($_POST['type']) ? 'redirect' : $_POST['type'];
$url_full = empty($_POST['url_full']) ? null : $_POST['url_full'];
if ($type === 'text' && $url_full === null)
{
    if (!empty($_POST['text']))
    {
        $url_full = $_POST['text'];
    }
    else if (!empty($_POST['content']))
    {
        $url_full = $_POST['content'];
    }
}
$description = empty($_POST['description']) ? null : $_POST['description'];

switch ($action)
{
    case 'shorten':
    default:
        if (!in_array($type, Link::$route_methods, true))
        {
            _api_error('Invalid link type');
        }

        try
        {
            $link = new Link();
            $link->url_full = $url_full;
            $link->description = $description;
            $link->type = $type;
            $link = $link->shorten();
        }
        catch (InvalidArgumentException $e)
        {
            _api_error($e->getMessage());
        }

        // Prep for return
        $link->short_url = Config::$url . '/' . $link->slug;

        _api_return($link);
        break;
}

_api_return($_POST);
