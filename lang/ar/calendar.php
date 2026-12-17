<?php

declare(strict_types=1);

return [
    'kinds' => ['graphic' => 'تصاميم', 'carousel' => 'كاروسيل', 'reel' => 'ريلز', 'story' => 'ستوري', 'video' => 'فيديوهات', 'ad_campaign' => 'حملات إعلانية', 'report' => 'تقارير'],
    'contract_limit' => 'يسمح هذا العقد بـ :limit :kind في :month؛ تمت جدولة :scheduled بالفعل.',
    'contract_limit_period' => 'يسمح هذا العقد بـ :limit :kind في الفترة التي تبدأ في :from؛ تمت جدولة :scheduled بالفعل.',
    'outside_contract' => 'لا يغطي أي عقد نشط تاريخ :date.',
    'no_deliverable' => 'العقد الذي يغطي :date لا يتضمن مخرجات من هذا النوع (:kind).',
    'dependency_after' => 'لا يمكن وضع «:title» في :date: فهو يحتاج إلى «:other_title» المحدد في :other_date. انقله إلى :other_date أو بعده.',
    'dependency_before' => 'لا يمكن وضع «:title» في :date: «:other_title» يعتمد عليه وهو في :other_date. انقله إلى :other_date أو قبله.',
    'not_movable' => '«:title» حالته :status ولم يعد قابلاً للنقل.',
    'no_plan_contract' => 'لا يوجد عقد نشط لهذا العميل.',
];
