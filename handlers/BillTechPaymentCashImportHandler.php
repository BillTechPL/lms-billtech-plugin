<?php
/**
 * BillTech
 *
 * @author Michał Kaciuba <michal@billtech.pl>
 */

class BillTechPaymentCashImportHandler
{
	function processCashImport(array $hookdata = array())
	{
		global $DB, $LMS;

		foreach ($hookdata['cashimports'] as $import) {
			$description = $import['description'];

			if (ConfigHelper::checkConfig('billtech.cashimport_enabled') && $description) {
				$description = preg_replace('/[,|]/', '', $description);
				preg_match('/ref[: ](\d{8}-\d{4,6})/i', $description, $matches);
				if (isset($matches[1])) {
					$reference_number = $matches[1];
					$payments = $DB->GetAll("SELECT id, amount, cashid FROM billtech_payments WHERE reference_number=? AND closed=0", array($reference_number));
					if (is_array($payments) && !empty($payments)) {
						foreach ($payments as $payment) {
							$cash = $LMS->GetCashByID($payment['cashid']);
							if ($cash && strpos($cash['comment'], BillTech::CASH_COMMENT) !== false) {
								$DB->Execute("UPDATE billtech_payments SET closed = 1, cashid = NULL WHERE id = ?", array($payment['id']));
								$LMS->DelBalance($payment['cashid']);
							}
						}
					}
				}
			}
		}

		// Only after the temporary payments above are deleted, otherwise each of them would be counted twice.
		if (ConfigHelper::checkConfig('billtech.cashimport_checkinvoices')) {
			$this->closePaidInvoices($hookdata['cashimports']);
		}

		return $hookdata;
	}

	/**
	 * Replaces LMS finances.cashimport_checkinvoices, which has to be disabled: LMS runs it before this hook,
	 * while the temporary payment is still in the balance, so it closes one invoice too many.
	 * The query and the closing rule are copied from LMSCashManager::CashImportCommit().
	 */
	private function closePaidInvoices(array $cashimports)
	{
		global $DB, $LMS;

		$customerids = array();
		foreach ($cashimports as $import) {
			if ($import['value'] > 0) {
				$customerids[$import['customerid']] = $import['customerid'];
			}
		}

		foreach ($customerids as $customerid) {
			$invoices = $DB->GetAll(
				'SELECT x.id, x.value FROM (
					SELECT d.id,
						(SELECT SUM(value*count) FROM invoicecontents WHERE docid = d.id) +
							COALESCE((
								SELECT SUM((a.value+b.value)*(a.count+b.count)) - SUM(b.value*b.count)
								FROM documents dd
								JOIN invoicecontents a ON (a.docid = dd.id)
								JOIN invoicecontents b ON (dd.reference = b.docid AND a.itemid = b.itemid)
								WHERE dd.reference = d.id
								GROUP BY dd.reference), 0) AS value,
						d.cdate
					FROM documents d
					WHERE d.customerid = ? AND d.type = ? AND d.closed = 0
					GROUP BY d.id, d.cdate
					UNION
					SELECT d.id, dn.value, d.cdate
					FROM documents d
					JOIN debitnotecontents dn ON dn.docid = d.id
					WHERE d.customerid = ?
				) x ORDER BY x.cdate',
				array($customerid, DOC_INVOICE, $customerid)
			);
			if (empty($invoices)) {
				continue;
			}

			// The balance already includes the imported payments.
			$value = $LMS->GetCustomerBalance($customerid);
			foreach ($invoices as $invoice) {
				$value += $invoice['value'];
			}
			$value = f_round($value);

			foreach ($invoices as $invoice) {
				$invoice['value'] = f_round($invoice['value']);
				if ($invoice['value'] > $value) {
					break;
				}
				// close the invoice and its credit notes
				$DB->Execute('UPDATE documents SET closed = 1 WHERE id = ? OR reference = ?', array($invoice['id'], $invoice['id']));
				$value -= $invoice['value'];
			}
		}
	}
}

