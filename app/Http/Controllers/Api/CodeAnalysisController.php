<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class CodeAnalysisController extends Controller
{
    public function analyze(Request $request)
    {
        $request->validate([
            'code' => 'required|string',
        ]);

        $binary = base_path('vendor/nunomaduro/phpinsights/bin/phpinsights');
        $binary = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $binary);

        $tempFolder = 'temp_analysis';
        $fullFolderPath = storage_path('app' . DIRECTORY_SEPARATOR . $tempFolder);
        
        if (!File::exists($fullFolderPath)) {
            File::makeDirectory($fullFolderPath, 0755, true);
        } else {
            File::cleanDirectory($fullFolderPath);
        }

        $fileName = 'code_to_check.php';
        $codeSnippet = str_contains($request->code, '<?php') ? $request->code : "<?php\n" . $request->code;
        $filePath = $fullFolderPath . DIRECTORY_SEPARATOR . $fileName;

        try {
            File::put($filePath, $codeSnippet);

            $lintOutput = shell_exec("php -l \"$filePath\" 2>&1");
            if (str_contains($lintOutput, 'Errors parsing')) {
                File::cleanDirectory($fullFolderPath);
                return response()->json([
                    'status' => 'error',
                    'message' => 'الكود يحتوي على أخطاء قواعدية (Syntax Error)',
                    'details' => trim(str_replace($filePath, 'your_code.php', $lintOutput))
                ], 422);
            }

            $command = "php \"$binary\" analyse \"$fullFolderPath\" --no-interaction --format=json 2>&1";
            $output = shell_exec($command);

            File::cleanDirectory($fullFolderPath);

            $start = strpos($output, '{');
            $end = strrpos($output, '}');

            if ($start !== false && $end !== false) {
                $jsonOnly = substr($output, $start, $end - $start + 1);
                $analysisData = json_decode($jsonOnly, true);
            } else {
                $analysisData = null;
            }

            if (json_last_error() !== JSON_ERROR_NONE || !$analysisData) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'تعذر تحليل الجودة، تأكد من إرسال كود PHP منطقي.',
                    'raw' => $output
                ], 500);
            }

            return response()->json([
                'status' => 'success',
                'summary' => [
                    'code_quality' => $analysisData['summary']['code'] ?? 0,
                    'complexity'   => $analysisData['summary']['complexity'] ?? 0,
                    'architecture' => $analysisData['summary']['architecture'] ?? 0,
                    'style'        => $analysisData['summary']['style'] ?? 0,
                ],
                'issues' => collect($analysisData['Code'])->map(function($item) {
                    return [
                        'title' => $item['title'],
                        'message' => $item['message']
                    ];
                })->take(10)
            ]);

        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }
}