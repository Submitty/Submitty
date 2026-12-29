<?php

namespace app\libraries;

use app\controllers\GlobalController;
use app\exceptions\OutputException;
use app\libraries\FileUtils;
use app\models\Breadcrumb;
use app\views\ErrorView;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\CommonMarkConverter;
use app\libraries\CustomCodeInlineRenderer;
use Twig\Extra\Markdown\MarkdownExtension;
use Twig\Extra\Markdown\MarkdownRuntime;
use Twig\Extra\Markdown\LeagueMarkdown;
use Ds\Set;

/**
 * Class Output
 *
 * We use this class to act as a wrapper around Twig as well as to hold our output
 * as we build it before final output either when we output at the end of the calling
 * class or if the application has thrown an uncaught exception
 */

class Output {
    private bool $render = true;

    /** @var bool Should we  */
    private bool $buffer_output = true;

    private $output_buffer = "";
    /** @var Breadcrumb[] */
    private array $breadcrumbs = [];
    private $page_name = "";
    /** @var array<string, mixed> */
    private array $loaded_views = [];

    /** @var Set<array{string,string}> */
    private ?Set $audio = null;
    /** @var Set<string> */
    private ?Set $css = null;
    /** @var Set<string> */
    private ?Set $js = null;
    /** @var Set<string> */
    private ?Set $module_js = null;
    /** @var String */
    private $manifest_json = "";
    /** @var String */
    private $service_worker = "";

    private bool $use_header = true;
    private bool $use_footer = true;
    private bool $use_mobile_viewport = false;

    private bool $content_only = false;

    private $start_time;

    private ?\Twig\Environment $twig = null;
    /** @var \Twig\Loader\LoaderInterface $twig */
    private ?\Twig\Loader\FilesystemLoader $twig_loader = null;
    private ?GlobalController $controller = null;

    /**
     * @var Core
     */
    protected $core;

    public function __construct(Core $core) {
        $this->core = $core;
        $this->start_time = microtime(true);
        $this->controller = new GlobalController($core);

        $this->audio = new Set();
        $this->css = new Set();
        $this->js = new Set();
        $this->module_js = new Set();
    }

    /**
     * Disables the render functions that call in a file/Twig, causing them to return null
     * immediately. This allows us to not have to mock out this class when we're using
     * it for the JSON response stuff.
     */
    public function disableRender() {
        $this->render = false;
    }

    /**
     * @return bool
     */
    public function getRender() {
        return $this->render;
    }

    public function getTwig(): ?\Twig\Environment {
        return $this->twig;
    }

    public function loadTwig($full_load = true) {
        $template_root = FileUtils::joinPaths(dirname(__DIR__), 'templates');

        // cache must be in a directory that is not hardened by php fpm 'ProtectSystem=full' property
        $cache_path = FileUtils::joinPaths('/', 'var', 'local', 'submitty', 'cache', 'twig');

        $debug = $full_load && $this->core->getConfig()?->isDebug();
        // set this to false to force caching even on development machine
        //$debug = false;

        $this->twig_loader = new \Twig\Loader\FilesystemLoader($template_root);
        $this->twig = new \Twig\Environment($this->twig_loader, [
            'cache' => $debug ? false : $cache_path,
            'debug' => $debug,
            'strict_variables' => $debug
        ]);

        if ($debug) {
            $this->twig->addExtension(new \Twig\Extension\DebugExtension());
        }


        $this->twig->addGlobal("core", $this->core);

        $this->twig->addFunction(new \Twig\TwigFunction("localize", function ($key, $default, $vals = []) {
            $config = $this->core->getConfig();
            if ($config) {
                $val = $config->getLocale()->fetchKey($key, $vals);
                if ($val) {
                    return $val;
                }
            }

            return $default;
        }));

        $this->twig->addFunction(new \Twig\TwigFunction("render_template", function (...$args) {
            return $this->renderTemplate(...$args);
        }, ["is_safe" => ["html"]]));
        $this->twig->addFunction(new \Twig\TwigFunction('base64_image', function (string $base64_data, string $mime_type, string $title): string {
                return <<<HTML
<img alt="{$title}" src="data:{$mime_type};base64,{$base64_data}" />
HTML;
        }, ['is_safe' => ['html']]));

        $this->twig->addFunction(new \Twig\TwigFunction("plurality_picker", function ($num, $single, $plural) {
            if ($num == 1) {
                return $single;
            }
            return $plural;
        }, ["is_safe" => ["html"]]));

        // For links that users set
        $this->twig->addFilter(new \Twig\TwigFilter("safe_link", function (?string $url): string {
            return Utils::isSafeLink($url ?? '') ? ($url ?? '') : '#';
        }));

        $this->twig->addFunction(new \Twig\TwigFunction("add_twig_module_js", function ($name): void {
            $this->addInternalModuleTwigJs($name);
        }));

        if ($full_load) {
            if ($this->core->getConfig()?->wrapperEnabled()) {
                $this->twig_loader->addPath(
                    FileUtils::joinPaths($this->core->getConfig()->getCoursePath(), 'site'),
                    'site_uploads'
                );
            }
            $this->twig->addFunction(new \Twig\TwigFunction("feature_flag_enabled", function (string $flag): bool {
                return $this->core->getConfig()->checkFeatureFlagEnabled($flag);
            }));
        }
        $this->twig->addFunction(new \Twig\TwigFunction('uniqid', function (): string {
            // more entropy
            return str_replace('.', '-', uniqid('', true));
        }));

        $config = ['html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 10];
        $converter = new CommonMarkConverter($config);
        $environment = $converter->getEnvironment();
        $environment->addExtension(new AutolinkExtension());
        $environment->addExtension(new TableExtension());
        $environment->addRenderer(FencedCode::class, new CustomFencedCodeRenderer());
        $environment->addRenderer(IndentedCode::class, new CustomIndentedCodeRenderer());
        $environment->addRenderer(Code::class, new CustomCodeInlineRenderer());

        $this->twig->addExtension(new MarkdownExtension());

        $this->twig->addRuntimeLoader(new class ($converter) implements \Twig\RuntimeLoader\RuntimeLoaderInterface {
            private CommonMarkConverter $converter;

            public function __construct(CommonMarkConverter $converter) {
                $this->converter = $converter;
            }

            public function load(string $class): ?MarkdownRuntime {
                if (MarkdownRuntime::class === $class) {
                    return new MarkdownRuntime(new LeagueMarkdown($this->converter));
                }
                return null;
            }
        });
    }

    public function setInternalResources() {
        $this->addVendorCss(FileUtils::joinPaths('fontawesome', 'css', 'all.min.css'));
        $this->addInternalCss(FileUtils::joinPaths('google', 'inconsolata.css'));
        $this->addInternalCss(FileUtils::joinPaths('google', 'pt_sans.css'));
        $this->addInternalCss(FileUtils::joinPaths('google', 'source_sans_pro.css'));

        $this->addVendorCss(FileUtils::joinPaths('jquery-ui', 'jquery-ui.min.css'));
        $this->addVendorCss(FileUtils::joinpaths('bootstrap', 'css', 'bootstrap-grid.min.css'));
        $this->addInternalCss('colors.css');
        $this->addInternalCss('server.css');
        $this->addInternalCss('global.css');
        $this->addInternalCss('menu.css');
        $this->addInternalCss('sidebar.css');
        $this->addInternalCss('bootstrap.css');
        $this->addInternalCss('diff-viewer.css');
        $this->addInternalCss('glyphicons-halflings.css');
        $this->addInternalCss('markdown.css');
        $this->addVendorCss(FileUtils::joinPaths('katex', 'katex.min.css'));

        $this->addVendorJs(FileUtils::joinPaths('jquery', 'jquery.min.js'));
        $this->addVendorJs(FileUtils::joinPaths('jquery-ui', 'jquery-ui.min.js'));
        $this->addVendorJs(FileUtils::joinPaths('js-cookie', 'js.cookie.min.js'));
        $this->addVendorJs(FileUtils::joinPaths('luxon', 'luxon.min.js'));
        $this->addInternalJs('diff-viewer.js');
        $this->addInternalJs('server.js');
        $this->addInternalJs('menu.js');
        $this->addInternalJs('testcase-output.js');
        $this->addInternalJs('markdown.js');

        // Add vue support
        $this->addVendorJs(FileUtils::joinPaths('vue', 'vue.runtime.global.prod.js'));
        $this->css->add($this->timestampResource('submitty-vue.css', 'mjs/vue'));
        $this->js->add($this->timestampResource('submitty-vue.umd.js', 'mjs/vue'));
    }

    /**
     * Similar to renderTemplate, this loads a View, but instead of returning it
     * to the user for use, it just appends it directly to the output buffer. This is
     * the general method that should be called within the application and only really
     * using renderTemplate when you plan to then use that rendered View in
     * rendering another View
     */
    public function renderOutput($view, string $function, ...$args) {
        if (!$this->render) {
            return null;
        }

        if ($this->buffer_output) {
            $this->output_buffer .= $this->renderTemplate($view, $function, ...$args);
        }
        else {
            $this->renderTemplate($view, $function, ...$args);
        }
    }

    /**
     * This function loads a ViewClass (if not done so already) and then calls the
     * requested ViewFunction passing it the rest of the vargs (2...) returning the parsed
     * View to the caller. The first argument is a string if it's a top level
     * view or an array of strings if its a view in a subdirectory/sub-namespace.
     * Additionally, we only pass in just the non "View" part of the class name that
     * we are looking for.
     *
     * Output()->renderTemplate("Error", "errorPage", $message)
     * Would load views\ErrorView->errorPage($message)
     *
     * Output()->renderTemplate(array("submission", "Global"), "header")
     * Would load views\submission\GlobalView->header()
     *
     * @return null|string
     */
    public function renderTemplate($view, string $function, ...$args) {
        if (!$this->render) {
            return null;
        }

        if (is_array($view)) {
            $view = implode("\\", $view);
        }
        $func = call_user_func_array([$this->getView($view), $function], $args);
        if ($func === false) {
            throw new OutputException("Cannot find function '{$function}' in requested view '{$view}'");
        }
        return $func;
    }

    /**
     * Please avoid using this function unless absolutely necessary.
     * Please use renderJsonSuccess, renderJsonFail and renderJsonError
     * instead to ensure JSON responses have consistent format.
     * @param mixed $json
     */
    public function renderJson($json) {
        // Responses are sent as text/html, so escape < and > in case a browser opens one as a page
        $this->output_buffer = json_encode($json, JSON_PRETTY_PRINT | JSON_HEX_TAG);
        $this->useFooter(false);
        $this->useHeader(false);
    }

    /**
     * Renders a json response for the "success" case
     *  (see http://submitty.org/developer/json_responses)
     * @param mixed|null $data Response data
     * @return array the unencoded response
     */
    public function renderJsonSuccess($data = null) {
        $response = [
            'status' => 'success',
            'data' => $data
        ];

        $this->renderJson($response);

        // Because sometimes the controllers want to return the response array
        return $response;
    }

    /**
     * Renders a json response for the "fail" case
     *  (see http://submitty.org/developer/json_responses)
     * @param string $message A non-blank failure message
     * @param mixed|null $data Response data
     * @param array $extra Extra data merged into the response array
     * @return array the unencoded response
     */
    public function renderJsonFail($message, $data = null, $extra = []) {
        $response = [
            'status' => 'fail',
            'message' => $message,
        ];

        if ($data !== null) {
            $response['data'] = $data;
        }

        // Merge $response second so it overwrites conflicting keys in $extra
        $response = array_merge($extra, $response);
        $this->renderJson($response);

        // Because sometimes the controllers want to return the response array
        return $response;
    }

    /**
     * Renders a json response for the "error" case
     *  (see http://submitty.org/developer/json_responses)
     * @param string $message A non-blank error message
     * @param mixed|null $data Response data
     * @param int $code Code to identify error case
     * @return array the unencoded response
     */
    public function renderJsonError($message, $data = null, $code = null) {
        $response = [
            'status' => 'error',
            'message' => $message,
        ];

        if ($data !== null) {
            $response['data'] = $data;
        }
        if ($code !== null) {
            $response['code'] = $code;
        }
        $this->renderJson($response);

        // Because sometimes the controllers want to return the response array
        return $response;
    }

    /**
     * Renders success/error messages and/or JSON responses.
     * @param string $message
     * @param bool $success
     * @param bool $show_msg
     * @return array
     */
    public function renderResultMessage($message, $success = true, $show_msg = true) {
        if ($show_msg == true) {
            if ($success) {
                $this->core->addSuccessMessage($message);
            }
            else {
                $this->core->addErrorMessage($message);
            }
        }

        if ($success === true) {
            return $this->renderJsonSuccess($message);
        }
        else {
            return $this->renderJsonFail($message);
        }
    }

    public function renderString($string) {
        $this->output_buffer .= $string;
    }

    public function renderFile($contents, $filename, $filetype = "text/plain") {
        $this->useFooter(false);
        $this->useHeader(false);
        $this->output_buffer = $contents;
        header("Content-Type: " . $filetype);
        header("Content-Disposition: attachment; filename=" . $filename);
        header("Content-Length: " . strlen($contents));
    }

    /**
     * Render a Twig template from the templates directory
     * @param string $filename Template file basename, file should be in site/app/templates
     * @param array $context Associative array of variables to pass into the Twig renderer
     * @return string Rendered page content
     */
    public function renderTwigTemplate(string $filename, array $context = []): string {
        try {
            return $this->twig->render($filename, $context);
        }
        catch (\Twig\Error\Error $e) {
            throw new OutputException("{$e->getMessage()} in {$e->getFile()}:{$e->getLine()}");
        }
    }

    /**
     * Render a Twig template from the templates directory and immediately output the
     * rendered page.
     * @see renderOutput() The same idea except for Twig
     * @param string $filename Template file basename, file should be in site/app/templates
     * @param array $context Associative array of variables to pass into the Twig renderer
     */
    public function renderTwigOutput(string $filename, array $context = []): void {
        if ($this->buffer_output) {
            $this->output_buffer .= $this->renderTwigTemplate($filename, $context);
        }
        else {
            echo $this->renderTwigTemplate($filename, $context);
        }
    }

    /**
     * Returns the requested view, initializing it if it's never been called before.
     * All views inheriet from BaseView which make them be a singleton and have the
     * getInstance method.
     *
     * @param string $class
     *
     * @return string
     */
    private function getView($class) {
        if (!str_starts_with($class, "app\\views")) {
            $class = "app\\views\\{$class}View";
        }
        if (!isset($this->loaded_views[$class])) {
            /** @noinspection PhpUndefinedMethodInspection */
            $this->loaded_views[$class] = new $class($this->core, $this);
        }

        return $this->loaded_views[$class];
    }

    public function getOutput() {
        $return = "";
        $return .= $this->renderHeader();
        $return .= $this->output_buffer;
        $return .= $this->renderFooter();
        return $return;
    }

    protected function renderHeader() {
        if ($this->use_header) {
            return $this->controller->header();
        }
        else {
            return '';
        }
    }

    protected function renderFooter() {
        if ($this->use_footer) {
            return $this->controller->footer();
        }
        else {
            return '';
        }
    }

    public function bufferOutput() {
        return $this->buffer_output;
    }

    public function disableBuffer() {
        if (!$this->buffer_output) {
            return;
        }
        $this->buffer_output = false;
        echo $this->renderHeader();
        $this->use_header = false;
        echo $this->output_buffer;
    }

    /**
     * Returns the stored output buffer that we've been building
     */
    public function displayOutput() {
        echo($this->getOutput());
    }

    /**
     * Display an error to the user as a general "500" type error as we should
     * only realistically be hitting this on "abnormal" usage
     * (coming from ExceptionHandler generally) and we are just aborting.
     * For handled exceptions, we would specify this within the execution as
     * just another possible view (such as viewing an invalid rubric id).
     * Additionally, we almost always want to die when we called this method, but
     * we've included a way to not die mainly just so that we can test this function.
     *
     * @param string $exception
     * @param bool $die
     *
     * @return string
     */
    public function showException($exception = "", $die = true) {
        // Load minimal twig if it hasn't been already because we're crashing
        // before $core->loadConfig() could be successfully run.
        if ($this->twig === null) {
            $this->loadTwig(false);
        }
        /** @var \app\views\ErrorView $view */
        $view = $this->getView(ErrorView::class);
        $exceptionPage = $view->exceptionPage($exception);
        // @codeCoverageIgnore
        if ($die) {
            die($exceptionPage);
        }

        return $exceptionPage;
    }

    /**
     * Display an error to the user as a general "500" type error as we should
     * only realistically be hitting this on "abnormal" usage
     * (coming from ExceptionHandler generally) and we are just aborting.
     * For handled exceptions, we would specify this within the execution as
     * just another possible view (such as viewing an invalid rubric id).
     * Additionally, we almost always want to die when we called this method, but
     * we've included a way to not die mainly just so that we can test this function.
     *
     * @param string $error
     * @param bool $die
     *
     * @return string
     */
    public function showError($error = "", $die = true) {
        $this->renderOutput(ErrorView::class, "errorPage", $error);
        // @codeCoverageIgnore
        if ($die) {
            die($this->getOutput());
        }

        return $this->getOutput();
    }

    public function addAudio(string $filename, string $url): void {
        $this->audio->add([$filename, $url]);
    }

    public function addInternalAudio(string $file, string $folder = 'audio'): void {
        $this->addAudio($file, $this->timestampResource($file, $folder));
    }

    public function addInternalCss($file, $folder = 'css') {
        $this->addCss($this->timestampResource($file, $folder));
    }

    public function addVendorCss($file) {
        $this->addCss($this->timestampResource($file, "vendor"));
    }

    public function addCss(string $url): void {
        $this->css->add($url);
    }

    public function addInternalModuleTwigJs(string $file) {
        $this->addModuleJs($this->timestampResource($file, 'mjs/twig'));
    }

    public function addInternalModuleJs(string $file) {
        $this->addModuleJs($this->timestampResource($file, 'mjs'));
    }

    public function addInternalJs($file, $folder = 'js') {
        $this->addJs($this->timestampResource($file, $folder));
    }

    public function addVendorJs($file) {
        $this->addJs($this->timestampResource($file, "vendor"));
    }

    public function addJs(string $url): void {
        $this->js->add($url);
    }

    public function addModuleJs(string $url): void {
        $this->module_js->add($url);
    }

    public function addServiceWorker(): void {
        /** add the manifest.js and serverice worker files to the page */
        $this->service_worker = ($this->timestampResource('sw.js', ''));
        $this->manifest_json = $this->timestampResource('manifest.json', '');
    }

    public function timestampResource($file, $folder) {
        $timestamp = filemtime(FileUtils::joinPaths(__DIR__, '..', '..', 'public', $folder, $file));
        return $this->core->getConfig()->getBaseUrl() . $folder . "/" . $file . (($timestamp !== 0) ? "?v={$timestamp}" : "");
    }

    /**
     * Enable or disable whether to use the global header
     */
    public function useHeader(bool $bool = true): void {
        $this->use_header = $bool;
    }

    public function useFooter(bool $bool = true): void {
        $this->use_footer = $bool;
    }

    public function setContentOnly(bool $bool = false): void {
        $this->content_only = $bool;
    }

    public function isContentOnly(): bool {
        return $this->content_only;
    }

    public function enableMobileViewport(): void {
        $this->use_mobile_viewport = true;
    }

    public function useMobileViewport(): bool {
        return $this->use_mobile_viewport;
    }

    public function addBreadcrumb($string, $url = null, $external_link = false, $use_as_heading = false) {
        $this->breadcrumbs[] = new Breadcrumb($this->core, $string, $url, $external_link, $use_as_heading);
    }

    public function addRoomTemplatesTwigPath() {
        $this->twig_loader->addPath(FileUtils::joinPaths(dirname(dirname(__DIR__)), 'room_templates'), $namespace = 'room_templates');
    }

    /**
     * @return array
     */
    public function getBreadcrumbs() {
        return $this->breadcrumbs;
    }

    public function setPageName($page_name) {
        $this->page_name = $page_name;
    }

    public function getPageName() {
        if (!empty($this->page_name)) {
            return $this->page_name;
        }
        return end($this->breadcrumbs)->getTitle();
    }

    /**
     * @return Set<array{string,string}>
     */
    public function getAudio(): Set {
        return $this->audio;
    }

    /**
     * @return Set<string>
     */
    public function getCss(): Set {
        return $this->css;
    }

    /**
     * @return Set<string>
     */
    public function getJs(): Set {
        return $this->js;
    }

    /**
     * @return Set<string>
     */
    public function getModuleJs(): Set {
        return $this->module_js;
    }

    public function getManifastPath(): string {
        return $this->manifest_json;
    }

    public function getServiceWorkerPath(): string {
        return $this->service_worker;
    }

    /**
     * @return float
     */
    public function getRunTime() {
        return (microtime(true) - $this->start_time);
    }

    /**
     * Builds a URL
     * @param string[] $parts
     */
    public function buildUrl(array $parts): string {
        return $this->core->buildUrl($parts);
    }

    /**
     * Builds a course URL (starts with /<semester>/<course>)
     * @param string[] $parts
     */
    public function buildCourseUrl(array $parts): string {
        return $this->core->buildCourseUrl($parts);
    }

    /**
     * Set the time zone that the twig date filter should display times in.  This will typically be set to the
     * logged in user's time zone.  If a user's time zone has not been set then the server time zone will be used.
     *
     * @param string $time_zone A time zone available in DateUtils::getAvailableTimeZones()
     */
    public function setTwigTimeZone(string $time_zone): void {
        $tz = $time_zone === 'NOT_SET/NOT_SET' ? $this->core->getConfig()->getTimezone() : $time_zone;
        /** @var \Twig\Extension\CoreExtension $extension */
        $extension = $this->twig->getExtension(\Twig\Extension\CoreExtension::class);
        $extension->setTimezone($tz);
    }

    /**
     * Adds the necessary CSS and JS to use a Select2 widget.
     * Select2 widgets allow you to preselect from options as well as
     * type your own option.
     */
    public function addSelect2WidgetCSSAndJs(): void {
        $this->addVendorJs(FileUtils::joinPaths('select2', 'js', 'select2.min.js'));
        $this->addVendorCss(FileUtils::joinPaths('select2', 'css', 'select2.min.css'));
        $this->addVendorCss(FileUtils::joinPaths(
            'select2',
            'bootstrap5-theme',
            'select2-bootstrap-5-theme.min.css'
        ));
        $this->addInternalCss("select-widgets.css");
        $this->addInternalJs("select-widgets.js");
        $this->addInternalCss("select2-override.css");
    }
}
