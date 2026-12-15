<?php

class BillTechPaymentsUpdater
{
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
		global $DB, $LMS;

		if ($this->verbose) {
			echo "Updating payments\n";
		}

		$now = time();
		$this->ensureBillTechInfoKeys();
		$last_sync = $this->getLastSync();

		$client = BillTechApiClientFactory::getClient();
		$path = "/pay/v1/payments/search" . "?fromDate=" . (ConfigHelper::checkConfig("billtech.debug") ? 0 : ($last_sync - 3600));

		$response = $client->get($path);

		if ($response->getStatusCode() != 200) {
			$DB->Execute("INSERT INTO billtech_log (cdate, type, description)  VALUES (?NOW?, ?, ?)", array('ERROR', "/pay/v1/payments returned code " . $response->getStatusCode() . "\n" . $response->getBody()));
			return;
		}
		if (ConfigHelper::checkConfig("billtech.debug")) {
			file_put_contents('/var/tmp/billtech_debug.txt', print_r($response->getBody(), true));
		}

		$payments = json_decode($response->GetBody());
		$DB->Execute("INSERT INTO billtech_log (cdate, type, description)  VALUES (?NOW?, ?, ?)", array('SYNC_SUCCESS', ''));
		$DB->BeginTrans();
		$DB->Execute("UPDATE billtech_info SET keyvalue = ? WHERE keytype = 'current_sync'", array($now));
		$customers = array();

		if ($this->verbose) {
			echo "Found " . count($payments) . " new payments\n";
		}

		if (!is_array($payments)) {
			return;
		}

		foreach ($payments as $payment) {
			$payment->paidAt = strtotime($payment->paidAt);

			if (!$payment->userId) {
				$DB->Execute("INSERT INTO billtech_log (cdate, type, description)  VALUES (?NOW?, ?, ?)", array('ERROR', json_encode($payment)));
				continue;
			}

			$ids = BillTechPaymentsUpdater::getBillTechPaymentsFromDb($payment);

			if (!$ids || !count($ids)) {
				// cash.customerid references customers(id): booking a payment of a customer missing in LMS
				// would fail and roll back the whole batch, so no later payment would ever be imported.
				if (!$this->customerExists($payment->userId)) {
					$this->logSkippedPayment($payment);
					continue;
				}

				$addbalance = array(
					'value' => $payment->amount,
					'type' => 100,
					'userid' => null,
					'customerid' => $payment->userId,
					'comment' => BillTech::CASH_COMMENT.' za: '.$payment->title,
					'time' => $payment->paidAt,
					'currency' => 'PLN',
				);

				$cashid = $this->addBalanceReturnCashIdOrFalse($addbalance);
				if ($cashid) {
					$title = isset($payment->title) ? $payment->title : '';
					$invoiceNumber = isset($payment->invoiceNumber) ? $payment->invoiceNumber : '';

					$amount = str_replace(',', '.', $payment->amount);

					$DB->Execute("INSERT INTO billtech_payments (cashid, ten, document_number, customerid, amount, title, reference_number, cdate, closed, token) "
						. "VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?)",
						array($cashid, '', $invoiceNumber, $payment->userId, $amount, $title, $payment->referenceNumber, $payment->paidAt, $payment->token));

					$customers[$payment->userId] = $payment->userId;
				}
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


		$DB->Execute("UPDATE billtech_info SET keyvalue = ? WHERE keytype='last_sync'", array($now));

		if (is_array($DB->GetErrors()) && sizeof($DB->GetErrors())) {
			$DB->RollbackTrans();
		} else {
			$DB->CommitTrans();
		}
	}

	private function customerExists($customerId)
	{
		global $DB;

		// customers.id is a 32-bit integer: on PostgreSQL a value out of range would abort the whole transaction.
		if (!preg_match('/^[1-9][0-9]{0,9}$/', (string)$customerId) || (int)$customerId > 2147483647) {
			return false;
		}

		return (bool)$DB->GetOne("SELECT 1 FROM customers WHERE id = ?", array($customerId));
	}

	/**
	 * The payment comes back from the API for at least an hour, so it is logged once.
	 */
	private function logSkippedPayment($payment)
	{
		global $DB;

		$description = "Payment skipped: customer with ID " . $payment->userId
			. " does not exist in LMS, book it manually\n" . json_encode($payment);

		if ($this->verbose) {
			echo $description . "\n";
		}

		if (!$DB->GetOne("SELECT 1 FROM billtech_log WHERE type = ? AND description = ?", array('ERROR', $description))) {
			$DB->Execute("INSERT INTO billtech_log (cdate, type, description)  VALUES (?NOW?, ?, ?)", array('ERROR', $description));
		}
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
