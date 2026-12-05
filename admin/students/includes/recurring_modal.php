<!-- Modal for Recurring Payment -->
<div class="modal fade" id="recurringModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content shadow-lg border-0">
      <div class="modal-header bg-light"><h5 class="modal-title fw-700">Setup Recurring Payment</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
      <form action="../fees/edit-schedule.php" method="POST">
        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
        <input type="hidden" name="student_id" value="<?= $id ?>">
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-sm-6">
              <label class="form-label small fw-600">Amount (£)</label>
              <input type="number" name="amount" class="form-control" min="0.01" step="0.01" placeholder="e.g. 120.00" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label small fw-600">Frequency</label>
              <select name="frequency" class="form-select" required>
                <option value="weekly">Weekly</option>
                <option value="fortnightly">Fortnightly</option>
                <option value="monthly" selected>Monthly</option>
                <option value="half_termly">Half-termly</option>
                <option value="termly">Termly</option>
                <option value="annual">Annual</option>
                <option value="per_session">Per Session</option>
                <option value="custom">Custom</option>
              </select>
            </div>
          </div>
          <div class="row g-3 mt-0">
            <div class="col-sm-6">
              <label class="form-label small fw-600">Next Invoice Date</label>
              <input type="date" name="next_invoice_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
            </div>
            <div class="col-sm-6">
              <label class="form-label small fw-600">Payment Method</label>
              <select name="payment_method" class="form-select">
                <option value="bacs">BACS / Transfer</option>
                <option value="cash">Cash</option>
                <option value="gocardless">GoCardless (Direct Debit)</option>
                <option value="stripe">Stripe (Card)</option>
              </select>
            </div>
          </div>
          <?php if (!empty($activeSchedule)): ?>
            <div class="alert alert-warning small mt-3 mb-0">
              This student already has an active plan (<?= formatMoney($activeSchedule['amount']) ?> / <?= str_replace('_', ' ', $activeSchedule['frequency']) ?>). Saving will replace it.
            </div>
          <?php endif; ?>
          <div class="mt-3 form-check">
            <input type="checkbox" class="form-check-input" name="auto_generate" id="autoGen" value="1" checked>
            <label class="form-check-label small" for="autoGen">Automatically generate invoice when due</label>
          </div>
        </div>
        <div class="modal-footer bg-light">
          <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-sm btn-primary">Enable Plan</button>
        </div>
      </form>
    </div>
  </div>
</div>
