<?php
require_once __DIR__ . '/includes/functions.php';
$pageTitle = 'FAQs | GreenCity';

$faqs = [
    ['How does waste move through GreenCity?',
     'Every day waste follows one fixed order: Household → Small collection vehicle → Secondary Collection Point (SCP) → Large garbage truck → Transfer station → Landfill → Final disposal record. The website does not allow any stage to be skipped. One Waste Batch ID (for example WB-20261125-0004) follows the waste through every stage.'],
    ['Do I need an account?',
     'Yes. Create a free citizen account, then open My Household to register your household (or join an existing one with its Household ID, e.g. HH-00012). Your household is linked to a ward, a collection route and an SCP.'],
    ['Where can I see when my waste is collected?',
     'Open Schedule. It shows the collection days and times of your household\'s route. You also get a notification each time your household is marked Collected or Not Collected.'],
    ['How do I submit and track a complaint?',
     'Open Report Issue, choose the ward, area / road and landmark, describe the problem and (optionally) attach a photo. Track Complaint lists every complaint with its number (GC-00012) and status. You can edit a complaint while it is still Pending.'],
    ['What does a collector do?',
     'A collector logs in, sees the assigned route, households and small vehicle, starts the daily collection, marks each household Collected or Not Collected with the quantity, then unloads at the assigned SCP to complete the trip. A collector cannot start work without an assigned route and vehicle.'],
    ['What does a supervisor do?',
     'Supervisors manage their wards: assign collectors and small vehicles to routes, send large vehicles from SCPs to transfer stations and landfills, verify completed trips, handle missed collections and vehicle breakdowns.'],
    ['Why can a small vehicle not go to the transfer station?',
     'Small vehicles only collect from households and deliver to SCPs. Large vehicles only carry waste from SCPs to transfer stations and from transfer stations to landfills. A vehicle can never carry more than its registered capacity.'],
    ['How can I join the GreenCity team?',
     'Open Apply for a Job and choose Collector or Supervisor. You must have passed the HSC with a GPA above 3.00 and be older than 18. If you are hired, the administrator creates your account with your own Collector ID or Supervisor ID.'],
    ['Can I create a collector, supervisor or admin account myself?',
     'No. Citizens can only create citizen accounts. All other accounts are created by an administrator.'],
];

require __DIR__ . '/includes/header.php';
?>
<section class="page-hero">
  <div class="eyebrow">HELP CENTRE</div>
  <h1>Frequently asked <em>questions.</em></h1>
  <p>Quick answers about reporting waste issues, tracking progress and the waste collection process.</p>
</section>

<section class="section">
  <div class="narrow">
    <?php foreach ($faqs as $f): ?>
      <details class="faq-item">
        <summary><?= h($f[0]) ?></summary>
        <p><?= h($f[1]) ?></p>
      </details>
    <?php endforeach; ?>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
