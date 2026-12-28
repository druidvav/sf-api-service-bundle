Api Service Symfony Bundle
=======================

Installation
------------

### Step 1: Download DvApiServiceBundle using composer

Require the `druidvav/api-service-bundle` with composer [Composer](http://getcomposer.org/).

```bash
$ composer require druidvav/api-service-bundle
```

### Step 2: Enable the bundle

Enable the bundle in the kernel:

```php
<?php

// app/AppKernel.php
public function registerBundles()
{
    $bundles = array(
        // ...
            new Druidvav\ApiServiceBundle\DvApiServiceBundle(),
        // ...
    );
}
```

### Step 3: Configure the DvApiServiceBundle


```yml
# app/config/config.yml

dv_api_service:
    logger: "@monolog.logger.api"
    strict_mode: true
```

`strict_mode` defaults to `true` and requires the `jsonrpc` member in each request.
Set it to `false` to accept requests that omit this member. If the member is
present, its only accepted value is the string `"2.0"`. All other request
validation still applies.

### Step 4:  Define your api service files


```yml
# src/AppBundle/Resources/config/services.yml

services:
    _defaults:
        autowire: true      # Automatically injects dependencies in your services.
        autoconfigure: true # Automatically registers your services as commands, event subscribers, etc.

    AppBundle\ApiService\:
        resource: '../../ApiService/*'
        tags: [ "jsonrpc.api-service" ]
```

### JSON-RPC request params

`JsonRpcRequest` accepts JSON-RPC 2.0 requests with an integer or string `id`, a
nonblank `method`, and a required `params` object or array. An object supplies
named parameters; an array supplies positional parameters. For example:

```json
{"jsonrpc":"2.0","id":0,"method":"item.get","params":{"code":"A1"}}
```

`getParams()` continues to return a PHP array, and `getParam()` returns a value
from that array, for compatibility with existing services. Nested JSON objects
and arrays are both decoded as PHP arrays.
