<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  Content.export
 *
 * @copyright   Copyright (C) 2023 Alikon. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Alikonweb\Plugin\Content\Export\Extension;

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Helper\ContentHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\Database\DatabaseAwareInterface;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Add a button to post a webservice, from either the single article view
 * or the articles list view (bulk export).
 *
 * @since  1.0.0
 */
final class Export extends CMSPlugin implements SubscriberInterface, DatabaseAwareInterface
{
    use DatabaseAwareTrait;
    /**
     * @return array
     * @since 1.0.0
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onBeforeRender'       => 'onBeforeRender',
            'onAjaxExport'         => 'onAjaxExport',
            'onAjaxExportDownload' => 'onAjaxExportDownload',
            'onAjaxExportProxy'    => 'onAjaxExportProxy',
        ];
    }

    /**
     * Maximum number of article IDs accepted in a single bulk export
     * AJAX request, to avoid abuse / resource exhaustion.
     *
     * @var    integer
     * @since  1.0.0
     */
    protected $maxBulkIds = 5;

    /**
     * Application object
     *
     * @var    CMSApplication
     * @since  1.0.0
     */
    protected $app;

    /**
     * URL to get the data.
     *
     * @var    string
     * @since  1.0.0
     */
    protected $getUrl = '';

    /**
     * URL to send the data.
     *
     * @var    string
     * @since  1.0.0
     */
    protected $postUrl = '';

    /**
     * Render the button, on both the single article view and the
     * articles list view.
     *
     * @return  void
     *
     * @since  1.0.0
     */
    public function onBeforeRender(): void
    {
        // Run in backend only
        if ($this->app->isClient('administrator') !== true) {
            return;
        }

        $option = $this->app->input->getCmd('option');
        $view   = $this->app->input->getCmd('view');

        if ($option !== 'com_content' || ($view !== 'article' && $view !== 'articles')) {
            return;
        }

        $domain        = $this->params->get('url', 'http://localhost');
        $this->postUrl = $domain . '/api/index.php/v1/content/articles';
        $this->getUrl  = $domain . '/api/index.php/v1/content';

        $canDo = ContentHelper::getActions('com_content');
        if (!$canDo->get('core.admin')) {
            return;
        }

        // For the articles list view, only show buttons when there are items displayed
        if ($view === 'articles') {
            $articlesModel = $this->app->bootComponent('com_content')->getMVCFactory()
                ->createModel('Articles', 'Administrator');

            if ((int) $articlesModel->getTotal() === 0) {
                return;
            }
        }

        $downloadFormat = $this->params->get('download_format', 'none');

        // Get an instance of the Toolbar and add the export button
        $toolbar = Toolbar::getInstance('toolbar');
        
        if ($downloadFormat !== 'none') {
            $toolbar->appendButton('Link', 'download', 'Download ' . strtoupper($downloadFormat), '#download-export');
        } else {
            $toolbar->appendButton('Link', 'upload', 'Export', '#');
        }

        // Auth credentials are intentionally excluded: they stay server-side
        // and are injected by the AJAX handlers, never sent to the browser.
        $scriptOptions = [
            'catid'          => $this->getConfiguredCatId(),
            'get'            => $this->getUrl,
            'post'           => $this->postUrl,
            'view'           => $view,
            'maxBulk'        => $this->getMaxBulkIds(),
            'downloadFormat' => $this->params->get('download_format', 'none'),
        ];

        // For the single article view, pre-load the current article data
        if ($view === 'article') {
            $id      = $this->app->input->getInt('id');
            $content = $this->app->bootComponent('com_content')->getMVCFactory();
            /** @var \Joomla\Component\Content\Administrator\Model\ArticleModel $model */
            $model = $content->createModel('Article', 'Administrator', ['ignore_request' => true]);
            $item  = $model->getItem($id);

            // Category and publish state are always enforced by the plugin
            // configuration, never left to whatever the article currently has.
            $item->catid = $this->getConfiguredCatId();
            $item->state = $this->getConfiguredState();
            unset($item->created_by, $item->typeAlias, $item->asset_id, $item->tagsHelper);

            $scriptOptions['title']   = $item->title;
            $scriptOptions['article'] = $item;
        }

        $wa = $this->app->getDocument()->getWebAssetManager();

        // Load language strings for JavaScript
        $this->loadLanguage();

        Text::script('PLG_CONTENT_EXPORT_CATEGORY_CHECK');
        Text::script('PLG_CONTENT_EXPORT_CATEGORY_CHECK_ERROR');
        Text::script('PLG_CONTENT_EXPORT_CATEGORY_NETWORK_ERROR');
        Text::script('PLG_CONTENT_EXPORT_NETWORK_ERROR');
        Text::script('PLG_CONTENT_EXPORT_CORS_GET_ERROR');
        Text::script('PLG_CONTENT_EXPORT_CORS_POST_ERROR');
        Text::script('PLG_CONTENT_EXPORT_CORS_PATCH_ERROR');
        Text::script('PLG_CONTENT_EXPORT_ARTICLE_SAVE_REQUIRED');
        Text::script('PLG_CONTENT_EXPORT_ARTICLE_UPDATE_REQUIRED');
        Text::script('PLG_CONTENT_EXPORT_ARTICLE_CREATED');
        Text::script('PLG_CONTENT_EXPORT_ARTICLE_NOT_CREATED');
        Text::script('PLG_CONTENT_EXPORT_ARTICLE_EXPORTED');
        Text::script('PLG_CONTENT_EXPORT_ARTICLE_CHECK');
        Text::script('PLG_CONTENT_EXPORT_ARTICLE_CHECKING');
        Text::script('PLG_CONTENT_EXPORT_ARTICLE_CHECK_HTTP_ERROR');
        Text::script('PLG_CONTENT_EXPORT_ARTICLE_VERIFY_NETWORK_ERROR');
        Text::script('PLG_CONTENT_EXPORT_ARTICLE_CREATE_NETWORK_ERROR');
        Text::script('PLG_CONTENT_EXPORT_ARTICLE_UPDATE_NETWORK_ERROR');
        Text::script('PLG_CONTENT_EXPORT_ARTICLE_UPDATE_HTTP_ERROR');
        Text::script('PLG_CONTENT_EXPORT_ARTICLE_MISSING_TITLE');
        Text::script('PLG_CONTENT_EXPORT_INVALID_CONFIG_OBJECT');
        Text::script('PLG_CONTENT_EXPORT_INVALID_CONFIG_REQUIRED');
        Text::script('PLG_CONTENT_EXPORT_BULK_NO_SELECTION');
        Text::script('PLG_CONTENT_EXPORT_BULK_TOO_MANY_SELECTED');
        Text::script('PLG_CONTENT_EXPORT_BULK_SELECTED');
        Text::script('PLG_CONTENT_EXPORT_BULK_LOCAL_HTTP_ERROR');
        Text::script('PLG_CONTENT_EXPORT_BULK_NO_ARTICLES');
        Text::script('PLG_CONTENT_EXPORT_BULK_COMPLETE');
        Text::script('PLG_CONTENT_EXPORT_BULK_FATAL_ERROR');
        Text::script('PLG_CONTENT_EXPORT_DOWNLOAD_COMPLETE');

        // Pass data to javascript
        $this->app->getDocument()->addScriptOptions('a-export', $scriptOptions);
        $wa->registerAndUseScript('plg_content_export', 'plg_content_export/aexport.js', [], ['defer' => true], []);
    }

    /**
     * AJAX handler used by the 'articles' list view to fetch a sanitised
     * export payload for a set of selected article IDs.
     *
     * The category and publish state applied to the exported payload are
     * always enforced from the plugin configuration and never trusted
     * from client input. Only users allowed to edit content may call
     * this endpoint.
     *
     * @return  array
     *
     * @throws  \Exception
     *
     * @since   1.0.0
     */
    public function onAjaxExport(Event $event): array
    {
        if (!$this->app->checkToken('POST')) {
            throw new \Exception(Text::_('JINVALID_TOKEN'), 403);
        }

        $user = $this->app->getIdentity();

        // Gate the whole endpoint behind a real ACL check: a valid CSRF
        // token alone is not authorization to read article bodies.
        if ($user === null || $user->guest || (!$user->authorise('core.edit', 'com_content') && !$user->authorise('core.edit.own', 'com_content'))) {
            throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $ids = $this->app->input->post->get('ids', [], 'ARRAY');

        if (empty($ids) || !\is_array($ids)) {
            throw new \Exception(Text::_('PLG_CONTENT_EXPORT_BULK_NO_IDS'), 400);
        }

        // Sanitise: only positive integers, deduplicated.
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));

        if (empty($ids)) {
            throw new \Exception(Text::_('PLG_CONTENT_EXPORT_BULK_NO_IDS'), 400);
        }

        if (\count($ids) > $this->getMaxBulkIds()) {
            throw new \Exception(Text::sprintf('PLG_CONTENT_EXPORT_BULK_TOO_MANY_IDS', $this->getMaxBulkIds()), 400);
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true);

        $query->select($db->quoteName(['id', 'title', 'alias', 'introtext', 'fulltext', 'language', 'metakey', 'metadesc', 'images']))
            ->from($db->quoteName('#__content'))
            ->whereIn($db->quoteName('id'), $ids)
            // Never export trashed content, regardless of what was selected client-side.
            ->where($db->quoteName('state') . ' != -2');

        $db->setQuery($query);
        $rows = $db->loadObjectList();

        $articles    = [];
        $pluginCatid = $this->getConfiguredCatId();
        $pluginState = $this->getConfiguredState();

        foreach ($rows as $row) {
            $exportItem            = new \stdClass();
            $exportItem->title     = (string) $row->title;
            $exportItem->alias     = (string) $row->alias;
            $exportItem->introtext = (string) $row->introtext;
            $exportItem->fulltext  = (string) $row->fulltext;

            // Category and publish state are always enforced by the plugin,
            // never taken from the article itself.
            $exportItem->catid    = $pluginCatid;
            $exportItem->state    = $pluginState;
            $exportItem->language = !empty($row->language) ? $row->language : '*';

            if (!empty($row->metakey)) {
                $exportItem->metakey = $row->metakey;
            }

            if (!empty($row->metadesc)) {
                $exportItem->metadesc = $row->metadesc;
            }

            if (!empty($row->images)) {
                $imagesObj          = json_decode($row->images);
                $exportItem->images = json_last_error() === JSON_ERROR_NONE ? $imagesObj : $row->images;
            }

            $articles[] = $exportItem;
        }

        $result = array_values($articles);

        // Add result to Event object for com_ajax dispatching
        $event->addResult($result);

        return $result;
    }

    /**
     * Returns the category ID configured for this plugin instance.
     * No arbitrary magic default: if it is not configured, 0 is
     * returned and callers/JS validation should treat that as "not set".
     *
     * @return  integer
     *
     * @since   1.0.0
     */
    private function getConfiguredCatId(): int
    {
        return (int) $this->params->get('catid', 0);
    }

    /**
     * Returns the publish state configured for this plugin instance.
     *
     * @return  integer
     *
     * @since   1.0.0
     */
    private function getConfiguredState(): int
    {
        return (int) $this->params->get('state', 0);
    }

    /**
     * Returns the maximum number of IDs allowed in a bulk operation.
     *
     * @return  integer
     *
     * @since   1.0.0
     */
    private function getMaxBulkIds(): int
    {
        return max(1, (int) $this->params->get('max_bulk_ids', 5));
    }

    /**
     * Returns HTTP headers for authenticating against the remote API.
     * Never exposed to the browser.
     *
     * @return  array<string, string>
     *
     * @since   1.0.0
     */
    private function getRemoteAuthHeaders(): array
    {
        $type = $this->params->get('authorization', '');
        $key  = (string) $this->params->get('key', '');

        if ($type === 'Bearer' && $key !== '') {
            return ['Authorization' => 'Bearer ' . $key];
        }

        if ($type === 'X-Joomla-Token' && $key !== '') {
            return ['X-Joomla-Token' => $key];
        }

        return [];
    }

    /**
     * Server-side proxy for remote API calls so the auth key never reaches the browser.
     * Accepts: action (checkCategory|checkArticle|postArticle|patchArticle), plus action-specific params.
     *
     * @return  array
     *
     * @throws  \Exception
     *
     * @since   1.0.0
     */
    public function onAjaxExportProxy(Event $event): array
    {
        if (!$this->app->checkToken('POST')) {
            throw new \Exception(Text::_('JINVALID_TOKEN'), 403);
        }

        $user = $this->app->getIdentity();

        if ($user === null || $user->guest || (!$user->authorise('core.edit', 'com_content') && !$user->authorise('core.edit.own', 'com_content'))) {
            throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $action  = $this->app->input->post->getCmd('action');
        $domain  = rtrim((string) $this->params->get('url', 'http://localhost'), '/');
        $baseGet = $domain . '/api/index.php/v1/content';
        $basePost = $domain . '/api/index.php/v1/content/articles';
        $headers = array_merge(['Content-Type' => 'application/json'], $this->getRemoteAuthHeaders());

        $curlHeaders = [];
        foreach ($headers as $name => $value) {
            $curlHeaders[] = $name . ': ' . $value;
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $curlHeaders);

        switch ($action) {
            case 'checkCategory':
                $catid = (int) $this->app->input->post->getInt('catid');
                curl_setopt($ch, CURLOPT_URL, $baseGet . '/categories/' . $catid);
                curl_setopt($ch, CURLOPT_HTTPGET, true);
                break;

            case 'checkArticle':
                $title = $this->app->input->post->getString('title');
                curl_setopt($ch, CURLOPT_URL, $baseGet . '/articles?filter[search]=' . urlencode($title));
                curl_setopt($ch, CURLOPT_HTTPGET, true);
                break;

            case 'postArticle':
                $body = $this->app->input->post->get('body', '', 'RAW');
                if (json_decode($body) === null) {
                    throw new \Exception('Invalid article payload.', 400);
                }
                curl_setopt($ch, CURLOPT_URL, $basePost);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
                break;

            case 'patchArticle':
                $remoteId = (int) $this->app->input->post->getInt('remoteId');
                $body     = $this->app->input->post->get('body', '', 'RAW');
                if (json_decode($body) === null) {
                    throw new \Exception('Invalid article payload.', 400);
                }
                curl_setopt($ch, CURLOPT_URL, $basePost . '/' . $remoteId);
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
                break;

            default:
                throw new \Exception('Invalid proxy action.', 400);
        }

        $body       = curl_exec($ch);
        $httpStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError  = curl_error($ch);

        if ($curlError) {
            throw new \Exception('Proxy request failed: ' . $curlError, 502);
        }

        $decoded = json_decode($body, true);
        $result  = [
            'status' => $httpStatus,
            'ok'     => $httpStatus >= 200 && $httpStatus < 300,
            'data'   => $decoded ?? $body,
        ];

        $event->addResult($result);

        return $result;
    }

    /**
     * AJAX handler that returns articles as a base64-encoded downloadable file.
     *
     * @return  array{filename: string, content: string}
     *
     * @throws  \Exception
     *
     * @since   1.0.0
     */
    public function onAjaxExportDownload(Event $event): array
    {
        if (!$this->app->checkToken('POST')) {
            throw new \Exception(Text::_('JINVALID_TOKEN'), 403);
        }

        $user = $this->app->getIdentity();

        if ($user === null || $user->guest || (!$user->authorise('core.edit', 'com_content') && !$user->authorise('core.edit.own', 'com_content'))) {
            throw new \Exception(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $format = $this->params->get('download_format', 'none');

        if ($format === 'none') {
            throw new \Exception('Download format not configured.', 400);
        }

        $ids = $this->app->input->post->get('ids', [], 'ARRAY');
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));

        if (empty($ids)) {
            throw new \Exception(Text::_('PLG_CONTENT_EXPORT_BULK_NO_IDS'), 400);
        }

        if (\count($ids) > $this->getMaxBulkIds()) {
            throw new \Exception(Text::sprintf('PLG_CONTENT_EXPORT_BULK_TOO_MANY_IDS', $this->getMaxBulkIds()), 400);
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['id', 'title', 'alias', 'introtext', 'fulltext', 'language', 'metakey', 'metadesc', 'images']))
            ->from($db->quoteName('#__content'))
            ->whereIn($db->quoteName('id'), $ids)
            ->where($db->quoteName('state') . ' != -2');

        $db->setQuery($query);
        $rows = $db->loadObjectList();

        $articles = [];

        foreach ($rows as $row) {
            $item            = new \stdClass();
            $item->title     = (string) $row->title;
            $item->alias     = (string) $row->alias;
            $item->introtext = (string) $row->introtext;
            $item->fulltext  = (string) $row->fulltext;
            $item->language  = !empty($row->language) ? $row->language : '*';

            if (!empty($row->metakey)) {
                $item->metakey = $row->metakey;
            }

            if (!empty($row->metadesc)) {
                $item->metadesc = $row->metadesc;
            }

            if (!empty($row->images)) {
                $decoded      = json_decode($row->images);
                $item->images = json_last_error() === JSON_ERROR_NONE ? $decoded : $row->images;
            }

            $articles[] = $item;
        }

        $filename = 'articles-export-' . date('Ymd-His');

        if ($format === 'xml') {
            $xml = new \SimpleXMLElement('<articles/>');

            foreach ($articles as $article) {
                $node = $xml->addChild('article');
                foreach ((array) $article as $k => $v) {
                    $node->addChild($k, htmlspecialchars((string) (\is_object($v) ? json_encode($v) : $v)));
                }
            }

            $content  = $xml->asXML();
            $mime     = 'application/xml';
            $filename .= '.xml';
        } else {
            $content  = json_encode($articles, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            $mime     = 'application/json';
            $filename .= '.json';
        }

        $result = [
            'filename' => $filename,
            'mime'     => $mime,
            'content'  => base64_encode($content),
        ];

        $event->addResult($result);

        return $result;
    }

}
