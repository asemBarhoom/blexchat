<?php

return [
    'branding' => '⚡ أُرسلت عبر Blexchat',
    // The question on TikTok's card that carries the "Follow us first" button (40 characters at most).
    'follow_card_question' => 'هل تابعتنا؟ اضغط على الزر 👇',
    // Sent with the button again when TikTok says they do not follow yet (40 characters at most, to fit the card).
    'follow_not_yet' => 'لم تتابعنا بعد. تابعنا ثم اضغط الزر 👇',
    // Why an automation handed a conversation over to the owner ("Handed over to you").
    'handover' => [
        'unmatched' => 'سأل عن شيء لا تجيب عنه الأتمتة.',
        'ai_unsure' => 'لم يكن Blexchat AI متأكداً من الإجابة.',
        'ai_limit' => 'وصل Blexchat AI إلى حد الردود لهذا الشهر.',
    ],

    // Setting a reminder on Free (the Reminders folder is a paid feature).
    'reminders_plan' => 'التذكيرات تحتاج باقة مدفوعة. رقِّ باقتك لتضبط تذكيراً.',

    // The email sent when a reminder is due.
    'reminder_due' => [
        'subject' => 'تذكير: محادثتك مع :name',
        'line' => 'طلبت أن نذكّرك بمحادثتك مع :name. هي بانتظارك في صندوق الوارد.',
        'button' => 'افتح صندوق الوارد',
    ],
];
