<?php
/**
 * @category    Sezzle
 * @package     Sezzle_Sezzlepay
 * @copyright   Copyright (c) Sezzle (https://www.sezzle.com/)
 */

namespace Sezzle\Sezzlepay\Controller\Adminhtml\Download;

use Exception;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Controller\Adminhtml\System;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\Response\Http\FileFactory;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NotFoundException;
use Magento\Framework\Filesystem;
use Sezzle\Sezzlepay\Helper\Data;
use Sezzle\Sezzlepay\Helper\Util;

/**
 * Class SezzleLog
 * Enables custom client log file to be accessed via an admin link
 */
class SezzleLog extends System
{
    /**
     * @var FileFactory
     */
    private $fileFactory;

    /**
     * @var Data
     */
    private $helper;

    /**
     * @var Filesystem
     */
    private $filesystem;

    /**
     * ClientLog constructor.
     * @param Context $context
     * @param FileFactory $fileFactory
     * @param Data $helper
     * @param Filesystem $filesystem
     */
    public function __construct(
        Context     $context,
        FileFactory $fileFactory,
        Data        $helper,
        Filesystem  $filesystem
    )
    {
        $this->fileFactory = $fileFactory;
        $this->helper = $helper;
        $this->filesystem = $filesystem;

        parent::__construct($context);
    }

    /**
     * Serve a redacted copy of the log, never the file as it sits on disk
     *
     * Merchants download this to send to Sezzle support. The file can still hold lines an
     * earlier version of this module wrote with shopper data and raw session IDs in clear, so
     * it goes through the same redaction as the cron upload. The copy is written to var/tmp and
     * removed once it has been sent.
     *
     * @return ResponseInterface|ResultInterface
     * @throws NotFoundException
     */
    public function execute()
    {
        $filePath = $this->getFilePath();

        $fileName = basename($filePath);

        try {
            $contents = $this->filesystem->getDirectoryRead(DirectoryList::ROOT)->readFile(ltrim($filePath, '/'));
            $tmpPath = 'tmp/sezzlepay-download-' . bin2hex(random_bytes(8)) . '.log';
            $this->filesystem->getDirectoryWrite(DirectoryList::VAR_DIR)
                ->writeFile($tmpPath, Util::redactLogContents($contents));

            return $this->fileFactory->create(
                $fileName,
                [
                    'type' => 'filename',
                    'value' => $tmpPath,
                    'rm' => true
                ],
                DirectoryList::VAR_DIR
            );
        } catch (Exception $e) {
            throw new NotFoundException(__($e->getMessage()));
        }
    }

    /**
     * Get the path to the current day's log file
     *
     * @return string
     */
    private function getFilePath(): string
    {
        $datedLogPath = $this->helper->getCurrentLogFilePath();

        // Use the dated log file if it exists (current day's logs)
        // Fall back to base file for backwards compatibility
        if (file_exists(BP . $datedLogPath)) {
            return $datedLogPath;
        }

        return Data::SEZZLE_LOG_FILE_PATH;
    }
}
