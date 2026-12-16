<?php

namespace KubernetesController;

use KubernetesController\Plugin\AbstractPlugin;
use KubernetesClient\Dotty\DotAccess;

/**
 * Goals:
 *   cleanups only happen is config is valid/present (ie: do not attempt 'cleanups' if config is invalid or not loaded)
 *   cleanups only happen if feature is enabled (ie: it will not remove resource when a feature changes state from enabled -> disabled)
 *
 * Class Controller
 * @package KubernetesController
 */
class Controller
{
    /**
     * Plugin init() failure modes
     *
     * throw: the failure propagates to the caller (historical behavior)
     * exit: the failure is logged and the process exits with a non-zero code
     * retry: the failure is logged, the plugin is skipped (other plugins are still loaded) and init is retried with backoff
     */
    const PLUGIN_INIT_FAILURE_MODE_THROW = 'throw';
    const PLUGIN_INIT_FAILURE_MODE_EXIT = 'exit';
    const PLUGIN_INIT_FAILURE_MODE_RETRY = 'retry';

    /**
     * Default initial delay (seconds) before retrying a failed plugin init, doubled on each consecutive failure
     */
    const DEFAULT_PLUGIN_INIT_RETRY_BACKOFF_INITIAL = 5;

    /**
     * Default maximum delay (seconds) before retrying a failed plugin init
     */
    const DEFAULT_PLUGIN_INIT_RETRY_BACKOFF_MAX = 300;

    /**
     * Failed plugin actions (doAction() returning false) are retried every failedActionWaitTime seconds, exceptions
     * escaping doAction() propagate (historical behavior)
     */
    const ACTION_FAILURE_MODE_THROW = 'throw';

    /**
     * Exceptions escaping doAction() are logged and treated as a failed action, failed actions are retried with
     * backoff (actionRetryBackoffInitial seconds doubling up to actionRetryBackoffMax)
     */
    const ACTION_FAILURE_MODE_RETRY = 'retry';

    const DEFAULT_ACTION_RETRY_BACKOFF_INITIAL = 30;

    const DEFAULT_ACTION_RETRY_BACKOFF_MAX = 300;

    /**
     * Controller ID
     *
     * @var string
     */
    private $controllerId;

    /**
     * Namespace of the controller ConfigMap
     *
     * @var string
     */
    private $configMapNamespace = 'kube-system';

    /**
     * Name of the controller ConfigMap
     *
     * @var string
     */
    private $configMapName;

    /**
     * Delay between failed invokeAction attempts on plugins
     *
     * @var int
     */
    private $failedActionWaitTime = 30;

    /**
     * Behavior when a plugin action fails (see ACTION_FAILURE_MODE_*)
     *
     * @var string
     */
    private $actionFailureMode = self::ACTION_FAILURE_MODE_THROW;

    /**
     * Initial delay (seconds) before retrying a failed plugin action (retry mode)
     *
     * @var int
     */
    private $actionRetryBackoffInitial = self::DEFAULT_ACTION_RETRY_BACKOFF_INITIAL;

    /**
     * Maximum delay (seconds) before retrying a failed plugin action (retry mode)
     *
     * @var int
     */
    private $actionRetryBackoffMax = self::DEFAULT_ACTION_RETRY_BACKOFF_MAX;

    /**
     * kubernetes client
     *
     * @var \KubernetesClient\Client
     */
    public $kubernetesClient;

    /**
     * Name of the controller
     *
     * @var string
     */
    private $name;

    /**
     * Currently loaded plugins
     *
     * @var AbstractPlugin[]
     */
    private $plugins = [];

    /**
     * Class name of registered plugins (should be canonical paths starting with slashes (\) if using namespaces)
     *
     * @var string[]
     */
    private $registeredPlugins = [];

    /**
     * Provides access to arbitrary data/objects that can be used by plugins.  For example client classes etc.
     *
     * @var array
     */
    public $registry = [];

    /**
     * controller state
     *
     * @var array
     */
    public $state = [];

    /**
     * Controller/Plugin store
     *
     * @var Store
     */
    private $store;

    /**
     * Whether the config should be loaded from configMap
     */
    private $configMapEnabled = true;

    /**
     * Whether the store should be usable by plugins
     *
     * @var bool
     */
    private $storeEnabled = true;

    /**
     * Namespace of the store ConfigMap
     *
     * @var string
     */
    private $storeNamespace = 'kube-system';

    /**
     * Name of the store ConfigMap
     *
     * @var string
     */
    private $storeName;

    /**
     * Behavior when a plugin init() fails (see PLUGIN_INIT_FAILURE_MODE_*)
     *
     * @var string
     */
    private $pluginInitFailureMode = self::PLUGIN_INIT_FAILURE_MODE_THROW;

    /**
     * Initial delay (seconds) before retrying a failed plugin init
     *
     * @var int
     */
    private $pluginInitRetryBackoffInitial = self::DEFAULT_PLUGIN_INIT_RETRY_BACKOFF_INITIAL;

    /**
     * Maximum delay (seconds) before retrying a failed plugin init
     *
     * @var int
     */
    private $pluginInitRetryBackoffMax = self::DEFAULT_PLUGIN_INIT_RETRY_BACKOFF_MAX;

    /**
     * Plugins waiting for an init retry (retry mode), keyed by plugin id
     *
     * @var array
     */
    private $failedPlugins = [];

    /**
     * Controller constructor.
     *
     * @param $name
     * @param \KubernetesClient\Client $kubernetesClient
     * @param array $options
     */
    public function __construct($name, \KubernetesClient\Client $kubernetesClient, $options = [])
    {
        $this->name = $name;
        $this->kubernetesClient = $kubernetesClient;

        if (isset($options['controllerId'])) {
            $this->controllerId = $options['controllerId'];
        }

        if (isset($options['configMapEnabled'])) {
            $this->configMapEnabled = (bool) $options['configMapEnabled'];
        }

        if (isset($options['configMapNamespace'])) {
            $this->configMapNamespace = $options['configMapNamespace'];
        }

        if (isset($options['configMapName'])) {
            $this->configMapName = $options['configMapName'];
        } else {
            $this->configMapName = $name.'-config';
        }

        if (isset($options['storeEnabled'])) {
            $this->storeEnabled = (bool) $options['storeEnabled'];
        }

        if (isset($options['storeNamespace'])) {
            $this->storeNamespace = $options['storeNamespace'];
        }

        if (isset($options['storeName'])) {
            $this->storeName = $options['storeName'];
        } else {
            $this->storeName = $name.'-store';
        }

        if (isset($options['pluginInitFailureMode'])) {
            $modes = [
                self::PLUGIN_INIT_FAILURE_MODE_THROW,
                self::PLUGIN_INIT_FAILURE_MODE_EXIT,
                self::PLUGIN_INIT_FAILURE_MODE_RETRY,
            ];
            if (!in_array($options['pluginInitFailureMode'], $modes, true)) {
                throw new \Exception('invalid pluginInitFailureMode: '.$options['pluginInitFailureMode'].' (valid: '.implode(', ', $modes).')');
            }
            $this->pluginInitFailureMode = $options['pluginInitFailureMode'];
        }

        if (isset($options['pluginInitRetryBackoffInitial'])) {
            $this->pluginInitRetryBackoffInitial = max(0, (int) $options['pluginInitRetryBackoffInitial']);
        }

        if (isset($options['pluginInitRetryBackoffMax'])) {
            $this->pluginInitRetryBackoffMax = max($this->pluginInitRetryBackoffInitial, (int) $options['pluginInitRetryBackoffMax']);
        }

        if (isset($options['actionFailureMode'])) {
            $modes = [
                self::ACTION_FAILURE_MODE_THROW,
                self::ACTION_FAILURE_MODE_RETRY,
            ];
            if (!in_array($options['actionFailureMode'], $modes, true)) {
                throw new \Exception('invalid actionFailureMode: '.$options['actionFailureMode'].' (valid: '.implode(', ', $modes).')');
            }
            $this->actionFailureMode = $options['actionFailureMode'];
        }

        if (isset($options['actionRetryBackoffInitial'])) {
            $this->actionRetryBackoffInitial = max(0, (int) $options['actionRetryBackoffInitial']);
        }

        if (isset($options['actionRetryBackoffMax'])) {
            $this->actionRetryBackoffMax = max($this->actionRetryBackoffInitial, (int) $options['actionRetryBackoffMax']);
        }
    }

    /**
     * Registered plugins class names
     *
     * @param $className
     * @throws \Exception
     */
    public function registerPlugin($className)
    {
        if (!class_exists($className)) {
            throw new \Exception('cannot register unknown class as plugin: '.$className);
        }

        if (!is_subclass_of($className, '\KubernetesController\Plugin\AbstractPlugin')) {
            throw new \Exception('plugin must inherit from \KuberetesController\Plugin\AbstractPlugin: '.$className);
        }

        if (!in_array($className, $this->registeredPlugins)) {
            $this->registeredPlugins[] = $className;
        }
    }

    /**
     * Get the kubernetes client instance
     *
     * @return \KubernetesClient\Client
     */
    public function getKubernetesClient()
    {
        return $this->kubernetesClient;
    }

    /**
     * Controller ConfigMap namespace
     *
     * @return string
     */
    public function getConfigMapNamespace()
    {
        return $this->configMapNamespace;
    }

    /**
     * Controller ConfigMap name
     *
     * @return string
     */
    public function getConfigMapName()
    {
        return $this->configMapName;
    }

    /**
     * Store ConfigMap namespace
     *
     * @return string
     */
    public function getStoreNamespace()
    {
        return $this->storeNamespace;
    }

    /**
     * Store ConfigMap name
     *
     * @return string
     */
    public function getStoreName()
    {
        return $this->storeName;
    }

    /**
     * Get value from the store
     *
     * @param $key
     * @return mixed
     */
    public function getStoreValue($key)
    {
        return $this->store->get($key);
    }

    /**
     * Set value in the store
     *
     * @param $key
     * @param $value
     * @return bool
     */
    public function setStoreValue($key, $value)
    {
        return $this->store->set($key, $value);
    }

    /**
     * Get controller name
     *
     * @return string
     */
    public function getName()
    {
        return $this->name;
    }

    /**
     * Get the state array for accessing stateful info in the plugins
     *
     * @return array
     */
    public function getState()
    {
        return $this->state;
    }

    /**
     * Set registry item
     *
     * @param $key
     * @param $value
     */
    public function setRegistryItem($key, $value)
    {
        $this->registry[$key] = $value;
    }

    /**
     * Get registry item
     *
     * @param $key
     * @return mixed
     */
    public function getRegistryItem($key)
    {
        return $this->registry[$key];
    }

    /**
     * Log message to console
     *
     * @param $message
     */
    public function log($message)
    {
        echo date("c").' '.$message."\n";
    }

    /**
     * Log watch event message to console
     *
     * @param $event
     */
    public function logEvent($event)
    {
        $objectPath = '/'.DotAccess::get($event, 'object.apiVersion');
        $ns = DotAccess::get($event, 'object.metadata.namespace', null);
        if ($ns) {
            $objectPath .= '/namespaces/' . $ns;
        }
        $objectPath .= '/'. DotAccess::get($event, 'object.kind');
        $objectPath .= '/'. DotAccess::get($event, 'object.metadata.name');

        $this->log($objectPath.' '.DotAccess::get($event, 'type').' - '.DotAccess::get($event, 'object.metadata.resourceVersion'));
    }

    /**
     * Determine if the controller ConfigMap exists and has been loaded
     *
     * @return bool
     */
    private function getConfigLoaded()
    {
        if (!isset($this->state['config'])) {
            return false;
        }
        return (bool) $this->state['config'];
    }

    /**
     * deinit and destroy all loaded plugins
     */
    private function stopPlugins()
    {
        foreach ($this->plugins as $plugin) {
            $plugin->deinit();
        }

        $this->plugins = [];
        $this->failedPlugins = [];
    }

    /**
     * Get the plugin init failure mode
     *
     * @return string
     */
    public function getPluginInitFailureMode()
    {
        return $this->pluginInitFailureMode;
    }

    /**
     * Behavior when a plugin action fails (see ACTION_FAILURE_MODE_*)
     *
     * @return string
     */
    public function getActionFailureMode()
    {
        return $this->actionFailureMode;
    }

    /**
     * Seconds to wait before re-attempting a failed plugin action
     *
     * @param int $failureCount consecutive failed attempts
     * @return int
     */
    public function getFailedActionWaitTime($failureCount)
    {
        if ($this->actionFailureMode != self::ACTION_FAILURE_MODE_RETRY) {
            return $this->failedActionWaitTime;
        }

        return (int) min(
            $this->actionRetryBackoffInitial * pow(2, min(max($failureCount, 1) - 1, 30)),
            $this->actionRetryBackoffMax
        );
    }

    /**
     * Instantiate and init a plugin honoring the configured failure mode
     *
     * @param $className
     * @param $pluginId
     * @param int $attempt
     * @throws \Throwable
     */
    private function startPlugin($className, $pluginId, $attempt = 1)
    {
        $plugin = new $className($this);

        // historical behavior: registered before init, failures propagate to the caller
        if ($this->pluginInitFailureMode == self::PLUGIN_INIT_FAILURE_MODE_THROW) {
            $this->plugins[] = $plugin;
            $plugin->init();
            return;
        }

        try {
            $plugin->init();
        } catch (\Throwable $e) {
            $this->log("plugin {$pluginId} failed to initialize: ".$e->getMessage());

            // release anything (ie: watches) the partially initialized plugin may hold
            try {
                $plugin->deinit();
            } catch (\Throwable $deinitException) {
                $this->log("plugin {$pluginId} failed to deinit: ".$deinitException->getMessage());
            }
            // watch closures reference the plugin (cycle), collect now so open connections are closed
            unset($plugin);
            gc_collect_cycles();

            if ($this->pluginInitFailureMode == self::PLUGIN_INIT_FAILURE_MODE_EXIT) {
                $this->log("exiting due to plugin {$pluginId} init failure (pluginInitFailureMode: exit)");
                exit(1);
            }

            $delay = (int) min(
                $this->pluginInitRetryBackoffInitial * pow(2, min($attempt - 1, 30)),
                $this->pluginInitRetryBackoffMax
            );
            $this->failedPlugins[$pluginId] = [
                'className' => $className,
                'attempt' => $attempt,
                'nextAttemptTime' => time() + $delay,
            ];
            $this->log("retrying plugin {$pluginId} init in {$delay}s (attempt {$attempt} failed)");

            return;
        }

        unset($this->failedPlugins[$pluginId]);
        $this->plugins[] = $plugin;

        if ($attempt > 1) {
            $this->log("plugin {$pluginId} initialized after {$attempt} attempts");
        }
    }

    /**
     * Retry init of failed plugins that are due (retry mode)
     */
    private function retryFailedPlugins()
    {
        foreach ($this->failedPlugins as $pluginId => $failed) {
            if (time() < $failed['nextAttemptTime']) {
                continue;
            }

            $this->log("retrying init of plugin {$pluginId}");
            $this->startPlugin($failed['className'], $pluginId, $failed['attempt'] + 1);
        }
    }

    /**
     * Get the list of currently loaded/enabled plugins.  This is useful if plugins need to access each other.
     *
     * @return AbstractPlugin[]
     */
    public function getPlugins()
    {
        return $this->plugins;
    }

    /**
     * Get a laoded/enabled plugin by IDs
     *
     * @param $id
     * @return AbstractPlugin
     */
    public function getPluginById($id)
    {
        foreach ($this->plugins as $plugin) {
            if ($plugin::getPluginId() == $id) {
                return $plugin;
            }
        }
    }

    /**
     * A user-supplied identifier used by the controller/plugins to identify resources belonging to this instance of the
     * controller.  It should be unique on a per-pfsense/per-cluster basis.
     *
     * @return string
     */
    public function getControllerId()
    {
        if (!empty($this->state['config']['controller-id'])) {
            return $this->state['config']['controller-id'];
        }

        return $this->controllerId;
    }

    /**
     * If configMap is enabled
     *
     * @return bool
     */
    public function getConfigMapEnabled()
    {
        return $this->configMapEnabled;
    }

    /**
     * If store is enabled
     *
     * @return bool
     */
    public function getStoreEnabled()
    {
        return $this->storeEnabled;
    }

    /**
     * Crude method to test if resources created by the controller match this controller/cluster
     *
     * @param $name
     * @return bool
     */
    public function isManagedResource($name)
    {
        $needle = $this->getControllerId();
        $length = strlen($needle);
        return (substr($name, 0, $length) === $needle);
    }

    public function setConfig($config)
    {
        if ($config !== null && !is_array($config)) {
            $config = yaml_parse($config);
        }

        // only (re)initialize plugins when the config actually changed (ie: not for metadata-only changes)
        if (!empty($config) && $this->getConfigLoaded() && $config == $this->state['config']) {
            return;
        }

        if (isset($this->state['config'])) {
            $this->state['deleted_config'] = $this->state['config'];
        }

        $this->state['config'] = $config;

        if (empty($config)) {
            $this->onConfigUnloaded();
        } else {
            $this->onConfigLoaded();
        }
    }

    /**
     * Invoked when config is ADDED or MODIFIED.  Re-initializes plugins.
     */
    private function onConfigLoaded()
    {
        $this->log('controller config loaded/updated');
        $this->stopPlugins();
        if (!$this->state['config']['enabled']) {
            $this->log('controller disabled');
            return;
        }

        foreach ($this->state['config']['plugins'] as $pluginId => $config) {
            if (!$config['enabled']) {
                continue;
            }

            $this->log('loading plugin '.$pluginId);

            foreach ($this->registeredPlugins as $className) {
                if ($className::getPluginId() == $pluginId) {
                    $this->startPlugin($className, $pluginId);
                    continue 2;
                }
            }

            $this->log("plugin {$pluginId} is not registered with the controller");
        }
    }

    /**
     * Invoked when config is DELETED.  Deletes plugins.
     */
    private function onConfigUnloaded()
    {
        $this->stopPlugins();
    }

    /**
     * Run loop for the controller
     *
     * @throws \Exception
     */
    public function main()
    {
        declare(ticks=1);
        pcntl_signal(SIGINT, function () {
            exit(0);
        });

        $kubernetesClient = $this->getKubernetesClient();
        $configMapEnabled = $this->getConfigMapEnabled();
        $storeEnabled = $this->getStoreEnabled();

        if ($storeEnabled) {
            $this->store = new Store($this);
            $this->store->init();
        }

        $watches = new \KubernetesClient\WatchCollection();

        $configMapNamespace = $this->getConfigMapNamespace();
        $configMapName = $this->getConfigMapName();

        $storeNamespace = $this->getStoreNamespace();
        $storeName = $this->getStoreName();

        //controller config
        if ($configMapEnabled) {
            $watches->addWatch($this->createConfigMapWatch($configMapNamespace, $configMapName));
        }

        if (isset($_ENV['USE_REACTPHP_LOOP']) && $_ENV['USE_REACTPHP_LOOP'] == '1' && class_exists('\React\EventLoop\Loop')) {
            \React\EventLoop\Loop::addPeriodicTimer(0.1, function () use ($watches, $configMapEnabled, $configMapNamespace, $configMapName, $storeNamespace, $storeName, $storeEnabled) {
                $this->mainTick($watches, $configMapEnabled, $configMapNamespace, $configMapName, $storeNamespace, $storeName, $storeEnabled);
            });
        } else {
            while (true) {
                // 0.1 seconds
                usleep(100 * 1000);
                $this->mainTick($watches, $configMapEnabled, $configMapNamespace, $configMapName, $storeNamespace, $storeName, $storeEnabled);
            }
        }
    }

    private function mainTick($watches, $configMapEnabled, $configMapNamespace, $configMapName, $storeNamespace, $storeName, $storeEnabled) {
        $watches->start(1);

        // do NOT perform anything until config is loaded
        if (!$this->getConfigLoaded()) {
            if ($configMapEnabled) {
                $this->log("waiting for ConfigMap {$configMapNamespace}/{$configMapName} to be present and valid");
                sleep(5);
            } else {
                $this->log("waiting for config to be present and valid");
                throw new \Exception("config must be set manually");
            }
            return;
        }

        // do NOT perform anything until store is ready
        if ($storeEnabled) {
            if (!$this->store->initialized()) {
                $this->log("waiting for store ConfigMap {$storeNamespace}/{$storeName} to be present and valid");
                $this->store->init();
                sleep(5);
                return;
            }
        }

        // update store data
        if ($storeEnabled) {
            $this->store->readWatches();
        }

        // retry plugins which failed to init
        $this->retryFailedPlugins();

        // process plugins
        foreach ($this->plugins as $plugin) {
            $plugin->preReadWatches();
            $plugin->readWatches();
            $plugin->postReadWatches();

            if ($plugin->getActionRequired()) {
                // be patient in failure scenarios
                if (!$plugin->getLastActionSuccess() && ((time() - $this->getFailedActionWaitTime($plugin->getActionFailureCount())) <= $plugin->getLastActionAttemptTime())) {
                    continue;
                }

                // wait for settle time
                $settleTime = $plugin->getSettleTime();
                $actionRequiredTime = $plugin->getActionRequiredTime();
                if ($settleTime > 0 &&
                    $actionRequiredTime > 0 &&
                    ((time() - $actionRequiredTime) <= $settleTime)) {
                    continue;
                }

                // wait for throttle time
                $throttleTime = $plugin->getThrottleTime();
                $lastActionAttemptTime = $plugin->getLastActionAttemptTime();
                if ($throttleTime > 0 &&
                    $lastActionAttemptTime > 0 &&
                    ((time() - $lastActionAttemptTime) <= $throttleTime)) {
                    continue;
                }

                $plugin->invokeAction();
            }
        }

        // update store data
        if ($storeEnabled) {
            $this->store->readWatches();
        }
    }

    /**
     * List + watch the controller ConfigMap
     *
     * NOTE: a ListWatch (bookmarks, duplicate events dropped, resync only emitting real differences) prevents the
     * ConfigMap being replayed as ADDED after the watch expires (410 Gone) which re-initialized all plugins
     *
     * @param $configMapNamespace
     * @param $configMapName
     * @return \KubernetesClient\Watch
     */
    private function createConfigMapWatch($configMapNamespace, $configMapName)
    {
        $callback = $this->getConfigMapWatchCallback();
        $listWatch = $this->getKubernetesClient()->createListWatch(
            "/api/v1/namespaces/{$configMapNamespace}/configmaps",
            ['fieldSelector' => "metadata.name={$configMapName}"],
            $callback
        );

        $attempt = 0;
        while (true) {
            try {
                $items = $listWatch->list();
                break;
            } catch (\Exception $e) {
                $attempt++;
                $delay = min(5 * (2 ** min($attempt - 1, 10)), 60);
                $this->log("failed to list ConfigMap {$configMapNamespace}/{$configMapName}: {$e->getMessage()}, retrying in {$delay}s");
                sleep($delay);
            }
        }

        foreach ($items as $item) {
            $callback(['type' => 'ADDED', 'object' => $item, 'oldObject' => null], $listWatch);
        }

        return $listWatch->getWatch();
    }

    /**
     * The callback for the controller ConfigMap watch
     *
     * @return \Closure
     */
    private function getConfigMapWatchCallback()
    {
        return function ($event, $watch) {
            switch ($event['type']) {
                case 'ADDED':
                case 'MODIFIED':
                    $this->setConfig(yaml_parse($event['object']['data']['config']));
                    break;
                case 'DELETED':
                    //$this->state['deleted_config'] = yaml_parse($event['object']['data']['config']);
                    $this->setConfig(null);
                    break;
            }
        };
    }
}
