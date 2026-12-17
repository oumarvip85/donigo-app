import 'dart:ffi' show Abi;

/// Téléphone Android 32 bits (ARM) : il lui faut l'APK « -32bits ».
bool get isArm32 => Abi.current() == Abi.androidArm;
