<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Patient Follow-up Letter</title>
  <style>
    body { color: #172033; font: 16px/1.55 Arial, sans-serif; margin: 0 auto; max-width: 780px; padding: 48px 36px; }
    header { border-bottom: 2px solid #245b73; margin-bottom: 32px; padding-bottom: 18px; }
    h1 { color: #173e55; font-size: 24px; margin: 0 0 4px; }
    .muted { color: #5b6574; }
    .details { border: 1px solid #d8dee7; margin: 24px 0; padding: 18px; }
    .details p { margin: 6px 0; }
    .signature { margin-top: 52px; }
    .print-action { margin-top: 30px; }
    @media print { body { padding: 0; } .print-action { display: none; } }
  </style>
</head>
<body>
  <header>
    <h1>Patient Follow-up Letter</h1>
    <div class="muted">Telemedicine reference: {{ $telemedicineRequest->reference }}</div>
  </header>

  <p>To the attending hospital team,</p>
  <p>Please continue follow-up care for the patient below according to the hospital record and telemedicine result.</p>

  <section class="details">
    <p><strong>Patient:</strong> {{ $telemedicineRequest->patient?->name ?: 'Patient' }}</p>
    <p><strong>Patient number:</strong> {{ $telemedicineRequest->patient?->matibabu_card ?: $telemedicineRequest->patient?->zan_id ?: 'Not recorded' }}</p>
    <p><strong>Hospital:</strong> {{ $telemedicineRequest->requestingFacility?->hospital_name ?: 'Not recorded' }}</p>
    <p><strong>Next appointment:</strong> {{ $telemedicineRequest->next_appointment_date?->format('d F Y') }}</p>
    @if ($telemedicineRequest->hospital_report_text)
      <p><strong>Hospital follow-up notes:</strong> {{ $telemedicineRequest->hospital_report_text }}</p>
    @endif
  </section>

  <p>Please bring this letter and the available telemedicine result to the next appointment.</p>
  <div class="signature">
    <p>Telemedicine Coordinator</p>
    <p class="muted">{{ trim(($telemedicineRequest->telemedicineCoordinator?->first_name ?? '').' '.($telemedicineRequest->telemedicineCoordinator?->middle_name ?? '').' '.($telemedicineRequest->telemedicineCoordinator?->last_name ?? '')) }}</p>
  </div>

  <button class="print-action" type="button" onclick="window.print()">Print letter</button>
</body>
</html>
