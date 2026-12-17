<?php

/**
 * Copyright © 2016-present Spryker Systems GmbH. All rights reserved.
 * Use of this software requires acceptance of the Evaluation License Agreement. See LICENSE file.
 */

namespace Spryker\Zed\GlueBackendApiApplicationAuthorizationConnector\Business\Processor\ProtectedPathAuthorization\Checker;

use Generated\Shared\Transfer\AuthorizationRequestTransfer;
use Generated\Shared\Transfer\RouteTransfer;
use Spryker\Zed\GlueBackendApiApplicationAuthorizationConnector\GlueBackendApiApplicationAuthorizationConnectorConfig;

class ProtectedPathAuthorizationChecker implements ProtectedPathAuthorizationCheckerInterface
{
    /**
     * @var string
     */
    protected const METHOD = 'method';

    /**
     * @var string
     */
    protected const PATH = 'path';

    /**
     * @var string
     */
    protected const GLUE_REQUEST_USER = 'glueRequestUser';

    /**
     * @var string
     */
    protected const METHODS = 'methods';

    /**
     * @var string
     */
    protected const IS_REGULAR_EXPRESSION = 'isRegularExpression';

    /**
     * @var array<string, string>
     */
    protected const RESOURCE_METHOD_TO_HTTP_METHOD_MAP = [
        'getCollection' => 'get',
    ];

    protected const string ROUTE_SEPARATOR_CHARACTERS = '\/';

    /**
     * @var \Spryker\Zed\GlueBackendApiApplicationAuthorizationConnector\GlueBackendApiApplicationAuthorizationConnectorConfig
     */
    protected $glueBackendApiApplicationAuthorizationConfig;

    /**
     * @var array<\Spryker\Zed\GlueBackendApiApplicationAuthorizationConnectorExtension\Dependency\Plugin\ProtectedPathCollectionExpanderPluginInterface>
     */
    protected array $protectedPathCollectionExpanderPlugins = [];

    /**
     * @param \Spryker\Zed\GlueBackendApiApplicationAuthorizationConnector\GlueBackendApiApplicationAuthorizationConnectorConfig $glueBackendApiApplicationAuthorizationConfig
     * @param array<\Spryker\Zed\GlueBackendApiApplicationAuthorizationConnectorExtension\Dependency\Plugin\ProtectedPathCollectionExpanderPluginInterface> $protectedPathCollectionExpanderPlugins
     */
    public function __construct(
        GlueBackendApiApplicationAuthorizationConnectorConfig $glueBackendApiApplicationAuthorizationConfig,
        array $protectedPathCollectionExpanderPlugins
    ) {
        $this->glueBackendApiApplicationAuthorizationConfig = $glueBackendApiApplicationAuthorizationConfig;
        $this->protectedPathCollectionExpanderPlugins = $protectedPathCollectionExpanderPlugins;
    }

    public function authorize(AuthorizationRequestTransfer $authorizationRequestTransfer): bool
    {
        $requestData = $authorizationRequestTransfer->getEntityOrFail()->getData();
        if (!isset($requestData[static::METHOD]) || !isset($requestData[static::PATH])) {
            return false;
        }
        $authorizationRequestTransfer->setPath($requestData[static::PATH]);
        $authorizationRequestTransfer->setMethod($requestData[static::METHOD]);

        $routeTransfer = (new RouteTransfer())
            ->setRoute($requestData[static::PATH])
            ->setMethod($requestData[static::METHOD]);

        if (!$this->isProtected($routeTransfer)) {
            return true;
        }

        return (bool)$authorizationRequestTransfer->getIdentityOrFail()->getIdentifier();
    }

    public function isProtected(RouteTransfer $routeTransfer): bool
    {
        $protectedPaths = $this->glueBackendApiApplicationAuthorizationConfig->getProtectedPaths();
        $protectedPaths = $this->executeProtectedPathCollectionExpanderPlugins($protectedPaths);

        if ($protectedPaths === []) {
            return false;
        }
        $method = $routeTransfer->getMethodOrFail();
        $route = $routeTransfer->getRouteOrFail();

        // The resource router resolves a resource route after trimming every leading and trailing `/` and `\`
        // (`\Spryker\Glue\GlueApplication\Router\ResourceRouter\Uri\UriParser::splitPath()`),
        // so `//resource` and `/resource\` reach `/resource`: a fully qualified path is compared trimmed on both sides,
        // and a regular expression is matched against the raw and the trimmed path.
        if ($this->isProtectedByPath($protectedPaths, $route, $method)) {
            return true;
        }

        foreach ($this->getPathSpellings($route) as $path) {
            if ($this->isProtectedByRegularExpression($protectedPaths, $path, $method)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    protected function getPathSpellings(string $path): array
    {
        return array_values(array_unique([
            $path,
            $this->getTrimmedPath($path),
        ]));
    }

    protected function getTrimmedPath(string $path): string
    {
        return sprintf('/%s', trim($path, static::ROUTE_SEPARATOR_CHARACTERS));
    }

    /**
     * @param array<string, mixed> $protectedPaths
     * @param string $path
     * @param string $method
     *
     * @return bool
     */
    protected function isProtectedByPath(
        array $protectedPaths,
        string $path,
        string $method
    ): bool {
        $trimmedPath = $this->getTrimmedPath($path);

        foreach ($protectedPaths as $protectedPathKey => $protectedPathData) {
            if (
                $this->getTrimmedPath((string)$protectedPathKey) === $trimmedPath
                && $this->checkIfRouteProtectedForMethods($protectedPathData, $method)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $protectedPath
     * @param string $method
     *
     * @return bool
     */
    protected function checkIfRouteProtectedForMethods(array $protectedPath, string $method): bool
    {
        if (!isset($protectedPath[static::METHODS])) {
            return true;
        }

        $normalizedMethods = $this->normalizeMethodNames($protectedPath[static::METHODS]);

        return in_array(strtolower($method), $normalizedMethods, true);
    }

    /**
     * @param array<string> $methods
     *
     * @return array<string>
     */
    protected function normalizeMethodNames(array $methods): array
    {
        return array_map(
            static fn (string $method): string => static::RESOURCE_METHOD_TO_HTTP_METHOD_MAP[$method] ?? $method,
            $methods,
        );
    }

    /**
     * @param array<string, mixed> $protectedPaths
     * @param string $path
     * @param string $method
     *
     * @return bool
     */
    protected function isProtectedByRegularExpression(
        array $protectedPaths,
        string $path,
        string $method
    ): bool {
        foreach ($protectedPaths as $protectedPathKey => $protectedPathData) {
            if (
                $protectedPathData[static::IS_REGULAR_EXPRESSION] === true
                && preg_match($protectedPathKey, $path)
                && $this->checkIfRouteProtectedForMethods($protectedPathData, $method)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $protectedPaths
     *
     * @return array<string, mixed>
     */
    protected function executeProtectedPathCollectionExpanderPlugins(array $protectedPaths): array
    {
        foreach ($this->protectedPathCollectionExpanderPlugins as $protectedPathCollectionExpanderPlugin) {
            $protectedPaths = $protectedPathCollectionExpanderPlugin->expand($protectedPaths);
        }

        return $protectedPaths;
    }
}
