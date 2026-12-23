<?php

namespace Tests\Support;

use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use RuntimeException;

/**
 * Finds this package's classes by the names of the PSR-4 files under src/,
 * and, by reflection, the parameters typed with a class or interface and
 * defaulting to null of the methods the container may call.
 *
 * Only file names are read, never file contents.
 */
trait SourceClassScan
{
    /**
     * Every PSR-4 class file under src/ with the class name it declares,
     * sorted by class name. Migrations, configuration and route files are not
     * classes and are left out. Nothing is loaded.
     *
     * @return array<string, class-string> relative path => class name
     */
    private static function sourceClassFiles(): array
    {
        $src = dirname(__DIR__, 2).'/src';
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $relative = substr($file->getPathname(), strlen($src) + 1);
            if (!str_ends_with($relative, '.php')
                || preg_match('#(^|/)(Migrations|migrations|config|routes)/#', $relative)
                || in_array(basename($relative), ['Routes.php', 'routes.php'], true)) {
                continue;
            }
            $classes[$relative] = 'ClarionApp\\PlaidIntegration\\'.str_replace('/', '\\', substr($relative, 0, -4));
        }
        asort($classes, SORT_STRING);

        return $classes;
    }

    /** Defines the host application's base controller, as the package's test case does. */
    private static function stubHostController(): void
    {
        if (!class_exists('App\Http\Controllers\Controller')) {
            eval('namespace App\Http\Controllers { class Controller { } }');
        }
    }

    /**
     * The source classes, loaded.
     *
     * @return list<class-string>
     */
    private static function sourceClasses(): array
    {
        self::stubHostController();

        $classes = [];
        foreach (self::sourceClassFiles() as $relative => $class) {
            if (!class_exists($class) && !interface_exists($class) && !trait_exists($class) && !enum_exists($class)) {
                throw new RuntimeException("{$relative} does not load as {$class}.");
            }
            $classes[] = $class;
        }

        return $classes;
    }

    /** A parameter typed with one class or interface name (nullable or not) and defaulting to null. */
    private static function hasNullClassDefault(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType
            && !$type->isBuiltin()
            && $parameter->isDefaultValueAvailable()
            && $parameter->getDefaultValue() === null;
    }

    /**
     * The methods the container may call with injected arguments, declared in
     * a source class: every constructor (private and protected ones too),
     * every handle() and __invoke(), and every public non-static method of a
     * class under ClarionApp\PlaidIntegration\Controllers\; each with its
     * parameters typed with a class or interface and defaulting to null,
     * sorted by class, method and parameter position. Nothing is called.
     *
     * @return list<array{class: string, method: string, visibility: string, parameter: string, position: int, type: string}>
     */
    private static function containerCalledParametersWithNullClassDefaults(): array
    {
        $found = [];
        foreach (self::sourceClasses() as $class) {
            $reflection = new ReflectionClass($class);
            $controller = str_starts_with($class, 'ClarionApp\\PlaidIntegration\\Controllers\\');

            $methods = $reflection->getMethods();
            usort($methods, fn (ReflectionMethod $a, ReflectionMethod $b) => strcmp($a->getName(), $b->getName()));
            foreach ($methods as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                $calledByContainer = $method->isConstructor()
                    || in_array($method->getName(), ['handle', '__invoke'], true)
                    || ($controller && $method->isPublic() && !$method->isStatic());
                if (!$calledByContainer) {
                    continue;
                }
                foreach ($method->getParameters() as $parameter) {
                    if (self::hasNullClassDefault($parameter)) {
                        $found[] = [
                            'class' => $class,
                            'method' => $method->getName(),
                            'visibility' => $method->isPrivate() ? 'private' : ($method->isProtected() ? 'protected' : 'public'),
                            'parameter' => $parameter->getName(),
                            'position' => $parameter->getPosition(),
                            'type' => $parameter->getType()->getName(),
                        ];
                    }
                }
            }
        }

        return $found;
    }
}
