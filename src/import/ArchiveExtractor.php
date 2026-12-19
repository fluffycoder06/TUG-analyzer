<?php

class ArchiveExtractor {

    private string $storageDirectory;
    private const FILE_NAMES = [
        'accelerometer.csv',
        'gyroscope.csv',
        'orientation.csv',
    ];

    public function __construct(string $storageDirectory, private int $maxFileSize = 20 * 1024 * 1024) {
        $this->storageDirectory = $storageDirectory;
    }

    public function extract(string $archiveURI): array {
        $zip = new ZipArchive();

        if ($zip->open($archiveURI, ZipArchive::CHECKCONS) !== true) {
            throw new InvalidArgumentException("Could not open zip archive");
        }

        $directory = null;
        $paths = [];

        try {

             $entries = [];
            foreach (self::FILE_NAMES as $name) {
                $mathes = 0;

                for ($index = 0; $index < $zip->numFiles; $index++) {
                    if (strtolower(basename($zip->getNameIndex($index))) === $name) {
                        $entries[$name] = $zip->getNameIndex($index);
                        $mathes++;
                    }
                }

                if ($mathes !== 1) {
                    throw new InvalidArgumentException("There must be only one file $name in the archive");
                }
            }

            $directory = $this->storageDirectory;
            if (!is_dir($directory)) {
                $created = mkdir($directory, 0700, true);

                if (!$created && !is_dir($directory)) {
                    throw new InvalidArgumentException("Could not create storage");
                }
            }

            $candidate = $this->storageDirectory . '/' . bin2hex(random_bytes(16));

            if (!mkdir($candidate, 0700)) {
                throw new RuntimeException("Could not create folder");
            }

            $directory = $candidate;

            foreach (self::FILE_NAMES as $name) {
                $paths[$name] = $directory . '/' . $name;
                $this->copyFile($zip, $entries[$name], $paths[$name]);
            }

            return $paths;
            
        } catch (\Throwable $error) {
            // Deletion of partically written files
            foreach ($paths as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }

            if ($directory !== null && $directory !== $this->storageDirectory) {
                rmdir($directory);
            }

            throw $error;
        
        } finally {
            $zip->close();
        }

    }
    
    private function copyfile(ZipArchive $zip, string $name, string $destination): void {
        $input = $zip->getStream($name);

        if ($input === false) {
            throw new InvalidArgumentException("Could not read $name");
        }

        try {
            $output = fopen($destination, 'xb');

            if ($output === false) {
                throw new InvalidArgumentException("Could not save $name");
            }

            try {
                $bytes = stream_copy_to_stream($input, $output, $this->maxFileSize + 1);

                if ($bytes === false || $bytes === 0 || $bytes > $this->maxFileSize || !feof($input)) {
                    throw new InvalidArgumentException("File if too big or written with an error");
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }
    }

}

?>