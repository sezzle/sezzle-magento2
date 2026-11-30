<?php
/*
 * @category    Sezzle
 * @package     Sezzle_Sezzlepay
 * @copyright   Copyright (c) Sezzle (https://www.sezzle.com/)
 */

namespace Sezzle\Sezzlepay\Cron;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Store\Api\StoreRepositoryInterface;
use Sezzle\Sezzlepay\Api\V1Interface;
use Sezzle\Sezzlepay\Helper\Data;
use Sezzle\Sezzlepay\Helper\Util;
use Sezzle\Sezzlepay\Gateway\Config\Config;

/**
 * Class SezzleLog
 * @package Sezzle\Sezzlepay\Model\Cron
 */
class SezzleLog
{

    /**
     * @var V1Interface
     */
    private $v1;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var File
     */
    private $file;

    /**
     * @var Data
     */
    private $helper;

    /**
     * @var StoreRepositoryInterface
     */
    private $storeRepository;

    /**
     * SezzleLog constructor.
     * @param Config $config
     * @param File $file
     * @param V1Interface $v1
     * @param Data $helper
     * @param StoreRepositoryInterface $storeRepository
     */
    public function __construct(
        Config                   $config,
        File                     $file,
        V1Interface              $v1,
        Data                     $helper,
        StoreRepositoryInterface $storeRepository
    )
    {
        $this->config = $config;
        $this->file = $file;
        $this->v1 = $v1;
        $this->helper = $helper;
        $this->storeRepository = $storeRepository;
    }

    /**
     * Jobs for sending sezzle.log to Sezzle
     * @throws LocalizedException
     */
    public function execute()
    {
        foreach ($this->storeRepository->getList() as $store) {
            $isLogsSendingToSezzleAllowed = $this->config->isLogsSendingToSezzleAllowed($store->getId());
            $isProductionMode = $this->config->getPaymentMode($store->getId()) === Config::PAYMENT_MODE_LIVE;
            if (!($isLogsSendingToSezzleAllowed && $isProductionMode)) {
                return;
            }

            $this->helper->logSezzleActions("****Cron started****");
            $merchantUUID = $this->config->getMerchantUUID();
            $this->helper->logSezzleActions("Merchant UUID : $merchantUUID");
            $logFilePath = BP . $this->helper->getCurrentLogFilePath();
            $logContents = $this->file->fileGetContents($logFilePath);
            if($logContents === false || empty($logContents)){
                $this->helper->logSezzleActions("No log contents to send.");
                return;
            }
            $this->v1->sendLogsToSezzle($merchantUUID, $this->redactLogContents($logContents), $store->getId());
            $this->helper->logSezzleActions("****Cron end****");
            return;
        }
    }

    /**
     * Redact the log file again on its way to Sezzle
     *
     * Today's file can still hold lines an earlier version of this module wrote before the
     * upgrade, with credentials and shopper data in clear, so it is not trusted to be clean.
     * Line by line so one oversized line that the pattern cannot process only costs that line
     * rather than the whole upload.
     *
     * @param string $contents
     * @return string
     */
    private function redactLogContents(string $contents): string
    {
        return implode("\n", array_map([Util::class, 'redactSensitiveText'], explode("\n", $contents)));
    }
}
