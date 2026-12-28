<?php

declare(strict_types=1);

namespace Ladybug\Exception;

/**
 * Every exception thrown by this library implements this interface, so callers can
 * catch the whole library with a single catch block.
 *
 * The classes that implement it are not `final`, except {@see IncompatibleLibraryException}, so an
 * application can narrow one further. A new subclass of an existing exception is not a breaking
 * change. A change of the class that an exception extends is one, and from 1.0.0 only a major
 * release can do it.
 */
interface LadybugException extends \Throwable {}
