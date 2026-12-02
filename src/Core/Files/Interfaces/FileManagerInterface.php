<?php
// file: Zara/Core/Files/Interfaces/FileManagerInterface.php
declare(strict_types=1);

namespace Zara\Core\Files\Interfaces;

use Zara\Core\Files\Interfaces\FileInterface;
use Zara\Core\Files\Exceptions\FileStorageException;
use Zara\Core\Files\Exceptions\FileValidationException;
use Zara\Core\Files\StoredFile;

/**
 * Defines the contract for a file management service.
 *
 * This interface outlines the core functionalities for handling uploaded files,
 * such as storing, validating, and deleting them.
 */
interface FileManagerInterface
{
    /**
     * Stores an uploaded file in a specified location.
     *
     * @param FileInterface $file The file to store.
     * @param string $destination The destination path.
     * @param string|null $filename Optional stored filename without its extension.
     * @throws FileValidationException When the upload is invalid or not an HTTP upload.
     * @throws FileStorageException When reading or writing the file fails.
     */
    public function store(FileInterface $file, string $destination, ?string $filename = null): StoredFile;

    /**
     * Validates an uploaded file based on predefined rules.
     *
     * @param FileInterface $file The file to validate.
     * @return bool Returns true if the file is valid, false otherwise.
     */
    public function validate(FileInterface $file): bool;

    /**
     * Deletes a file from the filesystem.
     *
     * @param string $path The path to the file.
     * @return bool Returns true on success, false otherwise.
     */
    public function delete(string $path): bool;
}
