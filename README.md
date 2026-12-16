# Intro
Re-usable controller class for creating powerful kubernetes integrations using
watches or standard RESTful calls.

# Example
See [sample.php](sample.php)

# Plugin init failures
`pluginInitFailureMode` controls what happens when a plugin `init()` fails (throws an `Exception` or `Error`):

 * `throw` (default): the failure propagates to the caller (historical behavior), note that when the config is loaded
   from a `ConfigMap` this happens inside a watch callback where the failure is swallowed, leaving the failed plugin
   registered and the remaining plugins not loaded
 * `exit`: the failure is logged and the process exits with code `1` (ie: let kubernetes restart the pod)
 * `retry`: the failure is logged, the remaining plugins are loaded and init of the failed plugin is retried with
   backoff (`pluginInitRetryBackoffInitial` seconds doubling up to `pluginInitRetryBackoffMax`, defaults `5` / `300`)

```
$controller = new KubernetesController\Controller($name, $kubernetesClient, [
    'pluginInitFailureMode' => 'retry',
    //'pluginInitRetryBackoffInitial' => 5,
    //'pluginInitRetryBackoffMax' => 300,
]);
```

# Action failures
When a plugin `doAction()` fails (returns `false`) the action is attempted again later. `actionFailureMode` controls
how:

 * `throw` (default): failed actions are retried every `30` seconds and exceptions escaping `doAction()` propagate
   (historical behavior, ie: the process exits)
 * `retry`: exceptions escaping `doAction()` are logged and treated as a failed action, failed actions are retried
   with backoff (`actionRetryBackoffInitial` seconds doubling up to `actionRetryBackoffMax`, defaults `30` / `300`)

```
$controller = new KubernetesController\Controller($name, $kubernetesClient, [
    'actionFailureMode' => 'retry',
    //'actionRetryBackoffInitial' => 30,
    //'actionRetryBackoffMax' => 300,
]);
```

# Config reloads
The config `ConfigMap` is tracked with a `ListWatch` (see `travisghansen/kubernetes-client-php`), plugins are only
re-initialized when the parsed config actually changes; metadata-only changes and watch reconnects (ie: after a
`410 Gone`) do not re-initialize plugins.

# TODO
 * add pre/post config loaded hooks
 * add controller init hook