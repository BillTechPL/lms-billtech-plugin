<?php

class BillTechPaymentsUpdater
{
	// The payments search starts this many seconds before last_sync.
	const SEARCH_OVERLAP = 3600;
	// How long a payment that failed to save (for a customer that exists) is fetched again.
	const PAYMENT_RETRY_PERIOD = 86400;

	const PAYMENT_IMPORTED = 'imported';
	const PAYMENT_EXISTING = 'existing';
	const PAYMENT_SKIPPED = 'skipped';
	const PAYMENT_RETRY = 'retry';

	private $linksManager;
	public $verbose;

	public function __construct($verbose = false)
	{
		$this->linksManager = new BillTechLinksManager($verbose);
		$this->verbose = $verbose;
	}

	public function checkForUpdate()
	{
		if (!ConfigHelper::getConfig('billtech.api_secret')) {
			if ($this->verbose) {
				echo "Missing api_secret\n";
			}
			return;
		}

		$this->checkExpired();
		$this->updatePayments();
		$this->clearOldLogs();
	}

	private function checkExpired()
	{
		global $DB, $LMS;
		$expiration = ConfigHelper::getConfig('billtech.payment_expiration', 5);

		if ($expiration == 'never') return;

		if ($this->verbose) {
			echo "Checking expired payments\n";
		}

		$DB->BeginTrans();
		$payments = $DB->GetAll("SELECT id, customerid, amount, cdate, cashid FROM billtech_payments WHERE closed = 0 AND ?NOW? > cdate + $expiration * 86400");

		if ($this->verbose && $payments) {
			echo "Closing " . count($payments) . " expired payments\n";
		}

		if (is_array($payments) && sizeof($payments)) {
			foreach ($payments as $payment) {
				$cash = $LMS->GetCashByID($payment['cashid']);
				if ($cash && strpos($cash['comment'], BillTech::CASH_COMMENT) !== false) {
					$DB->Execute("UPDATE billtech_payments SET closed = 1, cashid = NULL WHERE id = ?", array($payment['id']));
					$LMS->DelBalance($payment['cashid']);
				}
			}
		}
		if (is_array($DB->GetErrors()) && sizeof($DB->GetErrors())) {
			foreach ($DB->GetErrors() as $error) {
				echo $error['query'] . PHP_EOL;
				echo $error['error'] . PHP_EOL;
			}
			$DB->RollbackTrans();
		} else {
			$DB->CommitTrans();
		}
	}

	private
	function updatePayments()
	{
		global $DB;

		if ($this->verbose) {
			echo "Updating payments\n";
		}

		$now = time();
		$this->ensureBillTechInfoKeys();
		$last_sync = $this->getLastSync();

		$client = BillTechApiClientFactory::getClient();
		$path = "/pay/v1/payments/search" . "?fromDate=" . (ConfigHelper::checkConfig("billtech.debug") ? 0 : ($last_sync - self::SEARCH_OVERLAP));

		$response = $client->get($path);

		if ($response->getStatusCode() != 200) {
			$DB->Execute("INSERT INTO billtech_log (cdate, type, description)  VALUES (?NOW?, ?, ?)", array('ERROR', "/pay/v1/payments returned code " . $response->getStatusCode() . "\n" . $response->getBody()));
			return;
		}
		if (ConfigHelper::checkConfig("billtech.debug")) {
			file_put_contents('/var/tmp/billtech_debug.txt', print_r($response->getBody(), true));
		}

		$payments = json_decode($response->GetBody());

		if (!is_array($payments)) {
			$DB->Execute("INSERT INTO billtech_log (cdate, type, description)  VALUES (?NOW?, ?, ?)", array('ERROR', "/pay/v1/payments returned unexpected body\n" . $response->getBody()));
			return;
		}

		$DB->Execute("UPDATE billtech_info SET keyvalue = ? WHERE keytype = 'current_sync'", array($now));

		if ($this->verbose) {
			echo "Found " . count($payments) . " new payments\n";
		}

		// Each payment is saved in its own transaction: one payment that cannot be saved
		// must not roll back the others or keep last_sync from moving forward.
		$customers = array();
		$stats = array(self::PAYMENT_IMPORTED => 0, self::PAYMENT_EXISTING => 0, self::PAYMENT_SKIPPED => 0, self::PAYMENT_RETRY => 0);
		$oldestRetryPaidAt = null;

		foreach ($payments as $payment) {
			$status = $this->importPayment($payment, $now);
			$stats[$status]++;

			if ($status == self::PAYMENT_IMPORTED) {
				$customers[$payment->userId] = $payment->userId;
			} elseif ($status == self::PAYMENT_RETRY) {
				$oldestRetryPaidAt = $oldestRetryPaidAt === null ? $payment->paidAt : min($oldestRetryPaidAt, $payment->paidAt);
			}
		}

		if ($this->verbose) {
			echo "Updating " . count($customers) . " customers\n";
		}

		foreach ($customers as $customerid) {
			if (ConfigHelper::checkConfig('billtech.manage_cutoff')) {
				$this->checkCutoff($customerid);
			}

			$this->linksManager->updateCustomerBalance($customerid);
		}

		$new_last_sync = $now;
		if ($oldestRetryPaidAt !== null) {
			// The next search starts at last_sync - SEARCH_OVERLAP: keep the payment to retry inside it.
			$new_last_sync = max($last_sync, min($now, $oldestRetryPaidAt + self::SEARCH_OVERLAP));
		}

		$DB->Execute("UPDATE billtech_info SET keyvalue = ? WHERE keytype='last_sync'", array($new_last_sync));
		$DB->Execute("INSERT INTO billtech_log (cdate, type, description)  VALUES (?NOW?, ?, ?)", array('SYNC_SUCCESS',
			"fetched: " . count($payments)
			. ", imported: " . $stats[self::PAYMENT_IMPORTED]
			. ", already imported: " . $stats[self::PAYMENT_EXISTING]
			. ", skipped: " . $stats[self::PAYMENT_SKIPPED]
			. ", to retry: " . $stats[self::PAYMENT_RETRY]));
	}

	/**
	 * Books one payment from the BillTech API as a temporary cash entry and records it in billtech_payments.
	 *
	 * @return string one of the PAYMENT_* constants
	 */
	private function importPayment($payment, $now)
	{
		global $DB;

		$paymentJson = json_encode($payment);
		$payment->paidAt = strtotime($payment->paidAt);

		if (!$payment->userId) {
			$this->logPaymentError("Payment without userId skipped", $paymentJson);
			return self::PAYMENT_SKIPPED;
		}

		$ids = $this->getBillTechPaymentsFromDb($payment);
		if (is_array($ids) && count($ids)) {
			return self::PAYMENT_EXISTING;
		}

		// cash.customerid references customers(id): inserting a payment of a customer missing in LMS fails.
		// Such a payment will not succeed on retry, so it is skipped and has to be booked manually.
		if (!$this->customerExists($payment->userId)) {
			$this->logPaymentError("Payment skipped: customer with ID " . $payment->userId . " does not exist in LMS, book it manually", $paymentJson);
			return self::PAYMENT_SKIPPED;
		}

		$errorCountBefore = $this->getDbErrorCount();
		$DB->BeginTrans();

		$cashid = $this->addBalanceReturnCashIdOrFalse(array(
			'value' => $payment->amount,
			'type' => 100,
			'userid' => null,
			'customerid' => $payment->userId,
			'comment' => BillTech::CASH_COMMENT . ' za: ' . $payment->title,
			'time' => $payment->paidAt,
			'currency' => 'PLN',
		));

		if ($cashid) {
			$title = isset($payment->title) ? $payment->title : '';
			$invoiceNumber = isset($payment->invoiceNumber) ? $payment->invoiceNumber : '';
			$amount = str_replace(',', '.', $payment->amount);

			$DB->Execute("INSERT INTO billtech_payments (cashid, ten, document_number, customerid, amount, title, reference_number, cdate, closed, token) "
				. "VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?)",
				array($cashid, '', $invoiceNumber, $payment->userId, $amount, $title, $payment->referenceNumber, $payment->paidAt, $payment->token));
		}

		if ($cashid && !$this->getDbErrorsSince($errorCountBefore)) {
			$DB->CommitTrans();
		} else {
			$DB->RollbackTrans();
		}

		$errors = $this->getDbErrorsSince($errorCountBefore);
		if ($cashid && !$errors) {
			return self::PAYMENT_IMPORTED;
		}

		$errorText = $errors ? implode("\n", array_map(function ($error) {
			return $error['error'] . ' [' . $error['query'] . ']';
		}, $errors)) : 'cash entry not created';

		// The customer exists, so the error may be temporary: try again in the next runs, but not forever.
		if ($payment->paidAt >= $now - self::PAYMENT_RETRY_PERIOD) {
			$this->logPaymentError("Payment not imported, will retry for 24 h after the payment: " . $errorText, $paymentJson);
			return self::PAYMENT_RETRY;
		}

		$this->logPaymentError("Payment not imported, paid over 24 h ago so not retried, book it manually: " . $errorText, $paymentJson);
		return self::PAYMENT_SKIPPED;
	}

	private function customerExists($customerId)
	{
		global $DB;

		if (!preg_match('/^[1-9][0-9]{0,9}$/', (string)$customerId)) {
			return false;
		}

		return (bool)$DB->GetOne("SELECT 1 FROM customers WHERE id = ?", array($customerId));
	}

	/**
	 * A payment stays in the search window for at least SEARCH_OVERLAP, so each problem is logged once.
	 */
	private function logPaymentError($message, $paymentJson)
	{
		global $DB;

		$description = $message . "\n" . $paymentJson;

		if ($this->verbose) {
			echo $description . "\n";
		}

		if (!$DB->GetOne("SELECT 1 FROM billtech_log WHERE type = ? AND description = ?", array('ERROR', $description))) {
			$DB->Execute("INSERT INTO billtech_log (cdate, type, description)  VALUES (?NOW?, ?, ?)", array('ERROR', $description));
		}
	}

	private function getDbErrorCount()
	{
		global $DB;

		$errors = $DB->GetErrors();
		return is_array($errors) ? count($errors) : 0;
	}

	private function getDbErrorsSince($errorCount)
	{
		global $DB;

		$errors = $DB->GetErrors();
		if (!is_array($errors)) {
			return array();
		}

		// With [database] debug enabled LMS adds a 'DEBUG: NOERROR' entry for every successful query.
		return array_values(array_filter(array_slice($errors, $errorCount), function ($error) {
			return strpos($error['error'], 'DEBUG:') !== 0;
		}));
	}

	private
	function getBillTechPaymentsFromDb($payment) {
		global $DB;

		if ($payment->integrationVersion == 'V1') {
			return $DB->GetCol("SELECT id FROM billtech_payments WHERE token=?", array($payment->token));
		} else { //integrationVersion == 'V0'
			return $DB->GetCol("SELECT id FROM billtech_payments WHERE reference_number=?", array($payment->referenceNumber));
		}
	}

	private
	function checkCutoff($customerid)
	{
		global $DB, $LMS;
		$excluded_customergroups = ConfigHelper::getConfig('cutoff.excluded_customergroups', '');
		$customergroups = ConfigHelper::getConfig('cutoff.customergroups', '');
		if ($excluded_customergroups) {
			$excluded = $DB->GetOne("SELECT count(*) FROM customerassignments
                                WHERE customerassignments.customerid = ?
                                  AND customerassignments.customergroupid IN ($excluded_customergroups)", array($customerid));
			if ($excluded) return;
		}

		if ($customergroups) {
			$included = $DB->GetOne("SELECT count(*) FROM customerassignments
                                WHERE customerassignments.customerid = ?
                                  AND customerassignments.customergroupid IN ($customergroups)", array($customerid));
			if (!$included) return;
		}


		$extend_deadline = ConfigHelper::getConfig('cutoff.extend_deadline', 7);

		$extended_balance = $this->getCustomerDueBalance($customerid, $extend_deadline);
		$balance = $this->getCustomerDueBalance($customerid, 0);

		$cutoff_limit = ConfigHelper::getConfig('cutoff.limit', 0);

		if ($extended_balance >= $cutoff_limit) {
			$LMS->NodeSetU($customerid, TRUE);

			$cutoffstop = $DB->Execute("SELECT cutoffstop FROM customers WHERE id = ?", array($customerid));
			if ($cutoffstop > time() || $balance >= 0) {
				$LMS->NodeSetWarnU($customerid, FALSE);
			}

			$expiration = ConfigHelper::getConfig('billtech.payment_expiration', 5);
			$new_cutoffstop = time() + (int)$expiration * 86400;

			if ($new_cutoffstop > $cutoffstop) {
				$DB->Execute("UPDATE customers SET cutoffstop = ? WHERE id = ?", array($new_cutoffstop, $customerid));
			}
		}

	}

	private
	function getCustomerDueBalance($customerid, $extend_deadline)
	{
		global $DB;
		$filter = "((d.paytime > 0 AND cdate + ((d.paytime + $extend_deadline) * 86400) < ?NOW?)
			OR d.paytime = 0
			OR d.paytime IS NULL)";

		return $balance = $DB->GetOne("SELECT SUM(c.value) FROM cash c 
												LEFT JOIN documents d ON d.id = c.docid 
												WHERE $filter AND c.customerid = ?", array($customerid));
	}

	private
	function readBillTechInfo()
	{
		global $DB;
		$billTechInfo = array();
		$rows = $DB->GetAll("SELECT keytype, keyvalue FROM billtech_info");

		if (!is_array($rows)) {
			return array();
		}

		foreach ($rows as $row) {
			$billTechInfo[$row['keytype']] = $row['keyvalue'];
		}
		return $billTechInfo;
	}

	private function clearOldLogs()
	{
		global $DB;

		if ($this->verbose) {
			echo "Clearing old logs\n";
		}

		$DB->Execute("DELETE FROM billtech_log WHERE type='SYNC_SUCCESS' AND cdate<(?NOW? - ?);",
			array(ConfigHelper::getConfig('billtech.log_retention_days', 7) * 24 * 3600));
	}

	/**
	 * @return mixed
	 */
	private function getLastSync()
	{
		$billTechInfo = $this->readBillTechInfo();
		return isset($billTechInfo['last_sync']) ? $billTechInfo['last_sync'] : 0;
	}

	/**
	 * Without the 'last_sync' row the UPDATE at the end of updatePayments() matches nothing,
	 * so every run fetches the whole payment history (fromDate=-3600) and never moves forward.
	 * Recreate missing rows with the same values as the install script.
	 */
	private function ensureBillTechInfoKeys()
	{
		global $DB;

		foreach (array('last_sync', 'current_sync') as $keytype) {
			if ($DB->GetOne("SELECT COUNT(*) FROM billtech_info WHERE keytype = ?", array($keytype)) == 0) {
				$DB->Execute("INSERT INTO billtech_info (keytype, keyvalue) VALUES (?, ?)", array($keytype, 0));
				$DB->Execute("INSERT INTO billtech_log (cdate, type, description)  VALUES (?NOW?, ?, ?)",
					array('ERROR', "billtech_info: missing '$keytype' row, recreated"));
			}
		}
	}

	public static function addBalanceReturnCashIdOrFalse($addbalance) {
		global $DB, $LMS;

		$cashid = $LMS->AddBalance($addbalance);
		if ($cashid && $cashid == 1) {
			$cashid = $DB->GetLastInsertID('cash');
		}
		return $cashid;
	}
}
