<?php

return [

    'connect' => [
        'account_taken' => 'هذا الحساب مربوط بالفعل بمساحة عمل أخرى في Blexchat. اطلب الوصول من مالكها، أو اربط حساباً آخر.',
        'access_denied' => 'لم يُربط :channel. أغلقت النافذة أو لم تسمح بالوصول.',
        'account_ineligible' => 'هذا حساب شخصي. يعمل Blexchat مع الحسابات الاحترافية — حساب أعمال أو صانع محتوى.',
        'no_linked_page' => 'حساب Instagram هذا غير مربوط بصفحة Facebook، لذلك لن يرسل Instagram تعليقاته ورسائله إلى Blexchat. اربطه بصفحة من تطبيق Instagram (تعديل الملف الشخصي ← الصفحة)، ثم اربطه هنا من جديد واختر تلك الصفحة عندما يسألك Meta.',
        'tiktok_not_eligible' => 'لا يستطيع حساب TikTok هذا استخدام الرسائل عبر Blexchat بعد. يسمح TikTok بذلك فقط للحسابات التي لديها Advanced Access أو الحسابات التجارية الموثّقة (Verified Business Account): رقِّ الحساب من TikTok، ثم اربطه هنا من جديد.',
        'provider_error' => 'رفض :channel الربط. حاول مرة أخرى.',
        'state_invalid' => 'انتهت صلاحية تسجيل الدخول إلى :channel أو بدأه حساب آخر. حاول مرة أخرى.',
    ],
    'access_request' => [
        'token_invalid' => 'انتهت صلاحية هذا الطلب. اربط الحساب مرة أخرى لتطلب الوصول.',
    ],
    'fake' => [
        'title' => 'ربط إنستغرام (تجربة)',
        'switch' => 'English',
        'badge' => 'وضع الاختبار — لا يُستخدم أي حساب إنستغرام',
        'intro' => 'هذه الصفحة بديل تسجيل الدخول إلى إنستغرام على خوادم التطوير. اختر كيف يرد إنستغرام.',
        'allow' => 'سماح — حساب احترافي',
        'personal' => 'حساب شخصي (مرفوض)',
        'deny' => 'إلغاء',
    ],

    'already_connected' => 'هذا الحساب مربوط بالفعل.',
    'limit' => '{1} باقتك تسمح بقناة واحدة. رقِّ باقتك لربط المزيد.|[2,*] باقتك تسمح بـ :count قنوات. رقِّ باقتك لربط المزيد.',
    'disconnected' => 'فُصلت القناة.',
    'oauth_not_configured' => 'ربط هذه المنصة غير متاح على هذا الخادم بعد.',
    'oauth_state_invalid' => 'انتهت جلسة الربط. جرّب مرة أخرى.',
    'oauth_no_account' => 'لم تُرسل المنصة معرّف الحساب. جرّب مرة أخرى.',
    'provider_pending' => 'ربط :channel بانتظار موافقة :provider. سنفعّله فور صدورها.',
    'test_event_unsupported' => 'على :platform يمكن تجربة الرسائل والتعليقات فقط.',
    'not_delivered' => 'لم يوصل :platform الرسالة. جرّب مرة أخرى بعد قليل.',
    'outside_window' => 'لم تُرسل الرسالة: :platform يسمح بالرد خلال 24 ساعة فقط من آخر رسالة من الشخص.',
    'outside_window_tiktok' => 'لم تُرسل الرسالة: منعتها قواعد الرسائل في :platform. يسمح :platform بـ10 رسائل كحد أقصى خلال 48 ساعة من آخر رسالة من الشخص.',
    'not_live' => 'الرد على :platform غير متاح بعد.',
    'delivery_failed_again' => 'لم تُرسل الرسالة هذه المرة أيضاً. جرّب بعد قليل.',
    'platforms' => [
        'instagram' => 'Instagram',
        'whatsapp' => 'WhatsApp',
        'messenger' => 'Messenger',
        'tiktok' => 'TikTok',
    ],
];
