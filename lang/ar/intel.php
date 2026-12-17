<?php

declare(strict_types=1);

return [
    'occasion_date' => [
        'confirmed' => 'مؤكد',
        'tentative' => 'مبدئي: يُعلن التاريخ مساء اليوم السابق. لا تخطط له كتاريخ نهائي.',
        'unknown' => 'لا يوجد تاريخ معروف لهذه السنة',
        'basis' => ['rule' => 'من القاعدة الموثقة', 'hijri_estimate' => 'تقدير من التقويم الهجري (قد يختلف بيوم)', 'announcement' => 'أُعلن رسميا'],
    ],
    'occasion_errors' => [
        'occasion_exists' => 'هذه المناسبة موجودة في السجل.',
        'already_announced' => 'تم تسجيل إعلان لهذه السنة.',
    ],
    'coverage' => [
        'ok' => 'متاح',
        'not_available' => 'غير متاح',
        'occasion_registry' => 'سجل المناسبات',
        'news_rss' => 'RSS كوردستان 24',
        'human_capture' => 'جمع الأبحاث البشري',
        'model_scan' => 'مسح الباحث',
        'keyword_planner' => 'Google Keyword Planner',
        'web_search' => 'البحث على الويب ضمن القائمة المسموحة',
        'reason_keyword_planner' => 'لا يوجد وصول مربوط إلى Google Ads.',
        'reason_web_search' => 'لم يتم بناء محول لمزود البحث.',
        'reason_news_rss' => 'تعذرت قراءة الخلاصة.',
        'reason_model_scan' => 'لم يتم استيراد أي تشغيل رادار لهذا الأسبوع.',
        'reason_human_capture' => 'لم يتم تسجيل أي مهمة بحث لقطاع هذا العميل هذا الأسبوع.',
        'reason_empty_registry' => 'لا يحتوي السجل على أي إدخال موثق.',
    ],
    'lessons' => [
        'metrics_not_available' => 'الدروس المبنية على المقاييس غير متاحة حتى تتوفر المقاييس.',
        'rejection_title' => 'يرفض المالك العمل غالبا بسبب «:reason»',
        'rejection_body' => ':count من أصل :total موافقات محسومة لهذا العميل رُفضت أو أُعيدت بسبب «:reason». تحقق من ذلك قبل تقديم عمل مشابه.',
        'already_decided' => 'تم البت في هذا المرشح مسبقا.',
    ],
    'reasons' => [
        'off_brief' => 'خارج الموجز', 'wrong_angle' => 'زاوية خاطئة', 'factually_wrong' => 'خطأ في الوقائع', 'weak_evidence' => 'أدلة ضعيفة',
        'off_brand' => 'خارج الهوية', 'wrong_timing' => 'توقيت خاطئ', 'cultural_fit' => 'الملاءمة الثقافية', 'not_needed' => 'غير مطلوب', 'other' => 'أخرى',
    ],
    'evals' => [
        'not_available_agent' => 'تشغيل نسخة المحث على النموذج غير متاح حتى تتوفر نقطة دخول للتقييم في خدمة الوكلاء.',
        'not_available_judge' => 'حكم المراجع غير متاح حتى يُربط بتشغيل.',
        'fake_executor' => 'أعاد هذا التشغيل المخرجات المؤرشفة عبر المقيّم. يقيس الأداة وليس المحث.',
    ],
    'costs' => [
        'not_configured' => 'لا توجد بيانات اعتماد لتقرير الاستخدام لهذا المزود. لم تتم أي مطابقة.',
    ],
];
