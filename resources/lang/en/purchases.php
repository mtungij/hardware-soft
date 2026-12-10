<?php

return [
    'title' => 'Purchases',
    'create' => 'Create Purchase',
    'edit' => 'Edit Purchase',
    'receive' => 'Receive Purchase',
    'supplier' => 'Supplier',
    'product' => 'Product',
    'quantity' => 'Quantity',
    'buying_price' => 'Buying Price',
    'invalid_save_status' => 'Save this purchase as Draft or Ordered. Post a goods receipt to receive stock.',
    'received_requires_posting' => 'A purchase can only be marked Received by posting stock.',
    'receipt_access_denied' => 'You are not allowed to receive this purchase.',
    'invalid_receipt_item' => 'The receipt item does not match a product on this purchase.',
    'invalid_receipt_submission' => 'The receipt submission is invalid. Reopen the purchase to start a receipt.',
    'receipt_already_recorded' => 'This submission already has a goods receipt (:number). Check the receipt history before starting another.',
    'receipt_payload_conflict' => 'This submission was already recorded with different receipt details. Open the recorded receipt to review it.',
    'receipt_replay_unverifiable' => 'The original details of this submission cannot be verified. Open the recorded receipt to review it.',
    'receipt_posted' => 'Goods receipt :number was posted to inventory.',
];
