<?php

namespace App\Domain\AfterSign;

/**
 * Synthetic report text for the demo (no real patient, no real finding). Clearly labeled as synthetic.
 */
class SyntheticReports
{
    public const CT_AP_FOLLOWUP = <<<'TXT'
SYNTHETIC REPORT — demo data, not a real patient.
EXAM: CT abdomen and pelvis.
FINDINGS: Liver, spleen, pancreas and adrenal glands are unremarkable. A 9 mm indeterminate hypoattenuating nodule is seen in the right kidney lower pole, too small to characterize. No hydronephrosis. No free fluid.
IMPRESSION: Indeterminate 9 mm right renal lesion.
RECOMMENDATION: Follow-up renal ultrasound in 3 months is recommended to characterize the right renal lesion. Clinical correlation with prior imaging, if available, is suggested.
TXT;

    public const CT_AP_AMENDMENT = <<<'TXT'
SYNTHETIC REPORT — demo data, not a real patient.
EXAM: CT abdomen and pelvis.
FINDINGS: Liver, spleen, pancreas and adrenal glands are unremarkable. A 9 mm hypoattenuating nodule is seen in the right kidney lower pole; on review of the delayed images it is consistent with a simple cyst. No hydronephrosis. No free fluid.
IMPRESSION: 9 mm simple right renal cyst.
RECOMMENDATION: No imaging follow-up is required for the renal cyst. Clinical correlation with prior imaging, if available, is suggested.
TXT;
}
